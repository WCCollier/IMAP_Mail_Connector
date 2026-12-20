<?php
declare(strict_types=1);

/*
 * ImapMailbox against recorded fakes of the imap_* functions. This checks which calls are
 * made and with which flags. It does NOT prove behaviour against real ext-imap or Dovecot.
 */

namespace MailApi {
    final class ImapFake
    {
        /** @var list<array{0:string,1:array}> */
        public static array $calls = [];
        /** @var array<string,mixed> */
        public static array $ret = [];

        public static function call(string $fn, array $args): mixed
        {
            self::$calls[] = [$fn, $args];
            $r = self::$ret[$fn] ?? null;
            return $r instanceof \Closure ? $r(...$args) : $r;
        }

        public static function reset(array $ret = []): void
        {
            self::$calls = [];
            self::$ret = $ret + [
                'imap_open' => 'CONN', 'imap_check' => (object) ['Mailbox' => '{localhost:993}INBOX'], 'imap_msgno' => 1,
                'imap_errors' => false, 'imap_fetchbody' => 'body', 'imap_body' => 'body', 'imap_fetchheader' => "A: b\r\n\r\n",
                'imap_search' => false, 'imap_mail_move' => true, 'imap_setflag_full' => true, 'imap_clearflag_full' => true,
            ];
        }

        /** @return list<array> argument lists of every call to $fn */
        public static function to(string $fn): array
        {
            return array_column(array_filter(self::$calls, static fn (array $c): bool => $c[0] === $fn), 1);
        }
    }

    if (!extension_loaded('imap')) {
        foreach (['OP_READONLY' => 2, 'FT_UID' => 1, 'FT_PEEK' => 2, 'SE_UID' => 1, 'ST_UID' => 1, 'CP_UID' => 1, 'SA_ALL' => 31,
            'LATT_NOSELECT' => 2, 'IMAP_OPENTIMEOUT' => 1, 'IMAP_READTIMEOUT' => 2] as $k => $v) {
            define($k, $v);
        }
    }
    foreach (['imap_open', 'imap_check', 'imap_close', 'imap_errors', 'imap_alerts', 'imap_timeout', 'imap_status', 'imap_getmailboxes',
        'imap_search', 'imap_fetch_overview', 'imap_fetchheader', 'imap_fetchstructure', 'imap_fetchbody', 'imap_savebody', 'imap_body', 'imap_msgno',
        'imap_setflag_full', 'imap_clearflag_full', 'imap_mail_move', 'imap_expunge', 'imap_undelete'] as $fn) {
        eval("namespace MailApi; function $fn(...\$a) { return ImapFake::call('$fn', \$a); }");
    }
}

namespace {
    use MailApi\ImapFake;
    use MailApi\ImapMailbox;

    $open = static fn (string $folder = 'INBOX', bool $ro = true): ImapMailbox => ImapMailbox::open('{localhost:993/imap/ssl/novalidate-cert}', 'u', 'p', $folder, $ro, 10, 20);

    T::test('open: read-only, single attempt', static function () use ($open): void {
        ImapFake::reset();
        $open('INBOX.A&B');
        $a = ImapFake::to('imap_open')[0];
        T::same(['{localhost:993/imap/ssl/novalidate-cert}INBOX.A&-B', OP_READONLY, 1], [$a[0], $a[3], $a[4]]);
        T::same([], array_diff(['EXTERNAL', 'GSSAPI', 'NTLM', 'CRAM-MD5', 'LOGIN'], $a[5]['DISABLE_AUTHENTICATOR']), 'only PLAIN stays enabled');
        T::true(!in_array('PLAIN', $a[5]['DISABLE_AUTHENTICATOR'], true));
        ImapFake::reset();
        $open('INBOX', false);
        T::same(0, ImapFake::to('imap_open')[0][3]);
    });

    T::test('open: failures are told apart and never carry server text', static function () use ($open): void {
        $cases = [
            ['Can not authenticate to IMAP server: [AUTHENTICATIONFAILED] Authentication failed.', 'mailbox_auth_failed'],
            ['[UNAVAILABLE] Temporary authentication failure.', 'mailbox_unavailable'],
            ["Can't connect to localhost,993: Connection refused", 'mailbox_unavailable'],
            ['[CLOSED] IMAP connection broken (authenticate) Login failed.', 'mailbox_auth_failed'],
            ['some wording nobody expected at localhost', 'mailbox_auth_failed'],      // counted, so it cannot dodge the lockout
            ['', 'mailbox_auth_failed'],
        ];
        foreach ($cases as [$text, $code]) {
            ImapFake::reset(['imap_open' => false, 'imap_errors' => [$text]]);
            $e = T::error(502, $code, $open, $text);
            T::lacks('localhost', $e->getMessage());
        }
        ImapFake::reset(['imap_check' => (object) ['Mailbox' => '{localhost:993}<no_mailbox>']]);
        T::error(404, 'folder_not_found', $open);
        T::same(1, count(ImapFake::to('imap_close')), 'connection closed');
    });

    T::test('every body fetch uses FT_PEEK and UIDs', static function () use ($open): void {
        ImapFake::reset();
        $b = $open();
        $b->part(5, '1.2');
        $b->raw(5);
        T::same(['CONN', 5, '1.2', FT_UID | FT_PEEK], ImapFake::to('imap_fetchbody')[0]);
        T::same(['CONN', 5, FT_UID | FT_PEEK], ImapFake::to('imap_body')[0]);
        ImapFake::$ret['imap_savebody'] = true;
        $b->savePart(5, '2', 'STREAM');
        T::same(['CONN', 'STREAM', 5, '2', FT_UID | FT_PEEK], ImapFake::to('imap_savebody')[0]);
        ImapFake::$ret['imap_savebody'] = false;
        T::error(502, 'mailbox_error', static fn () => $b->savePart(5, '2', 'STREAM'));
        ImapFake::$ret['imap_msgno'] = 0;
        T::error(404, 'message_not_found', static fn () => $b->part(6, '1'));
    });

    T::test('search: no match, failure and charset', static function () use ($open): void {
        ImapFake::reset();
        $b = $open();
        T::same([], $b->search('ALL'));
        T::same(['CONN', 'ALL', SE_UID, ''], ImapFake::to('imap_search')[0]);
        $b->search('SUBJECT "é"');
        T::same('UTF-8', ImapFake::to('imap_search')[1][3]);
        ImapFake::$ret['imap_errors'] = ['boom'];
        T::error(502, 'mailbox_error', static fn () => $b->search('ALL'));
    });

    T::test('structure is normalised', static function () use ($open): void {
        ImapFake::reset(['imap_fetchstructure' => (object) ['type' => 1, 'subtype' => 'MIXED', 'parts' => [
            (object) ['type' => 0, 'encoding' => 4, 'subtype' => 'PLAIN', 'bytes' => 12, 'parameters' => [(object) ['attribute' => 'CHARSET', 'value' => 'UTF-8']]],
            (object) ['type' => 3, 'encoding' => 3, 'subtype' => 'PDF', 'bytes' => 99, 'disposition' => 'ATTACHMENT', 'parameters' => new stdClass(),
                'dparameters' => [(object) ['attribute' => 'FILENAME', 'value' => 'a.pdf']]],
        ]]]);
        $s = $open()->structure(1);
        T::same(['multipart', 'mixed'], [$s['type'], $s['subtype']]);
        T::same(['quoted-printable', ['charset' => 'UTF-8']], [$s['parts'][0]['encoding'], $s['parts'][0]['params']]);
        T::same(['base64', 'attachment', ['filename' => 'a.pdf'], []], [$s['parts'][1]['encoding'], $s['parts'][1]['disposition'], $s['parts'][1]['dparams'], $s['parts'][1]['params']]);
    });

    T::test('move refuses when EXPUNGE would remove other messages', static function () use ($open): void {
        ImapFake::reset(['imap_search' => [3]]);
        $b = $open('INBOX', false);
        T::error(409, 'folder_has_deleted_messages', static fn () => $b->move(5, 'INBOX.Archive'));
        T::same([], [...ImapFake::to('imap_mail_move'), ...ImapFake::to('imap_expunge')]);
        ImapFake::$ret['imap_search'] = false;
        $b->move(5, 'INBOX.Büro');
        T::same(['CONN', '5', 'INBOX.B&APw-ro', CP_UID], ImapFake::to('imap_mail_move')[0]);
        T::same(1, count(ImapFake::to('imap_expunge')));
        ImapFake::$ret['imap_mail_move'] = false;
        T::error(502, 'mailbox_error', static fn () => $b->move(5, 'INBOX.Archive'));
        T::same(1, count(ImapFake::to('imap_expunge')), 'no expunge after a failed copy');
    });

    T::test('move re-checks for deleted messages before it expunges', static function () use ($open): void {
        // 1st DELETED search (before): none. 2nd (after the copy marked our message): only ours. Expunge goes ahead.
        $n = 0;
        ImapFake::reset(['imap_search' => static function () use (&$n): array|false {
            return ++$n === 1 ? false : [5];
        }]);
        $open('INBOX', false)->move(5, 'INBOX.CleanupReview');
        T::same([['CONN', 'DELETED', SE_UID, ''], ['CONN', 'DELETED', SE_UID, '']], ImapFake::to('imap_search'));
        T::same(1, count(ImapFake::to('imap_expunge')));
        T::same([], ImapFake::to('imap_undelete'));

        // Another client marked a message deleted in between: no EXPUNGE, our mark is taken off, the caller is told.
        $n = 0;
        ImapFake::reset(['imap_search' => static function () use (&$n): array|false {
            return ++$n === 1 ? false : [3, 5];
        }]);
        $b = $open('INBOX', false);
        $e = T::error(409, 'move_incomplete', static fn () => $b->move(5, 'INBOX.CleanupReview'));
        T::same(1, count(ImapFake::to('imap_mail_move')), 'the copy was made');
        T::same([], ImapFake::to('imap_expunge'), 'but nothing was expunged');
        T::same([['CONN', '5', FT_UID]], ImapFake::to('imap_undelete'));
        T::has('not removed from the source', $e->getMessage());
    });

    T::test('headers are fetched without touching the body or any flag', static function () use ($open): void {
        ImapFake::reset();
        $b = $open('INBOX', true);
        $b->header(5);
        T::same([['CONN', 5, FT_UID]], ImapFake::to('imap_fetchheader'));
        T::same([], [...ImapFake::to('imap_fetchbody'), ...ImapFake::to('imap_body'), ...ImapFake::to('imap_setflag_full'), ...ImapFake::to('imap_clearflag_full')]);
        T::same(OP_READONLY, ImapFake::to('imap_open')[0][3], 'listing connections are read-only');
    });

    T::test('only \\Seen and \\Flagged can be set; close never expunges', static function () use ($open): void {
        ImapFake::reset();
        $b = $open('INBOX', false);
        $b->setFlag(5, '\\Seen', true);
        $b->setFlag(5, '\\Flagged', false);
        T::same(['CONN', '5', '\\Seen', ST_UID], ImapFake::to('imap_setflag_full')[0]);
        T::same(['CONN', '5', '\\Flagged', ST_UID], ImapFake::to('imap_clearflag_full')[0]);
        $threw = false;
        try {
            $b->setFlag(5, '\\Deleted', true);
        } catch (LogicException) {
            $threw = true;
        }
        T::true($threw);
        $b->close();
        T::same([['CONN']], ImapFake::to('imap_close'));
    });

    T::test('folder names: strip the server, decode, report status', static function () use ($open): void {
        ImapFake::reset([
            'imap_getmailboxes' => [(object) ['name' => '{localhost:993}INBOX.B&APw-ro', 'delimiter' => '.', 'attributes' => 0],
                (object) ['name' => '{localhost:993}INBOX', 'delimiter' => '.', 'attributes' => LATT_NOSELECT]],
            'imap_status' => (object) ['messages' => 2, 'unseen' => 1, 'uidvalidity' => 7, 'uidnext' => 9],
        ]);
        $f = $open()->folders(true);
        T::same(['INBOX', 'INBOX.Büro'], array_column($f, 'name'));
        T::same([false, 2], [$f[0]['selectable'], $f[1]['messages']]);
        T::same(1, count(ImapFake::to('imap_status')), 'no status on unselectable folders');
    });
}
