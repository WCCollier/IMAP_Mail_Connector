<?php
declare(strict_types=1);

namespace MailApi;

/**
 * ext-imap implementation.
 *
 * Reading never sets \Seen: folders are opened with OP_READONLY (IMAP EXAMINE) and every
 * body fetch also passes FT_PEEK. The imap_* calls are deliberately left unqualified so
 * the tests can supply fakes in this namespace.
 */
final class ImapMailbox implements Mailbox
{
    private const TYPES = ['text', 'multipart', 'message', 'application', 'audio', 'image', 'video', 'model', 'other'];
    private const ENCODINGS = [3 => 'base64', 4 => 'quoted-printable'];

    private function __construct(private readonly mixed $c, private readonly string $server, private readonly string $folder)
    {
    }

    public static function open(
        string $server,
        string $username,
        #[\SensitiveParameter] string $password,
        string $folder,
        bool $readonly,
        int $openTimeout,
        int $readTimeout,
    ): self {
        if (!function_exists('imap_open') && !function_exists(__NAMESPACE__ . '\\imap_open')) {
            throw new ApiError(503, 'imap_unavailable', 'The PHP imap extension is not available.');
        }
        imap_timeout(IMAP_OPENTIMEOUT, $openTimeout);
        imap_timeout(IMAP_READTIMEOUT, $readTimeout);
        // One attempt only. The retry count (1) applies to each authentication method, so leave just
        // PLAIN: otherwise one bad password could fail once with PLAIN and again with LOGIN.
        $c = @imap_open($server . self::encode($folder), $username, $password, $readonly ? OP_READONLY : 0, 1,
            ['DISABLE_AUTHENTICATOR' => ['EXTERNAL', 'GSSAPI', 'NTLM', 'CRAM-MD5', 'LOGIN']]);
        $errors = implode(' ', imap_errors() ?: []);       // also empties c-client's error stack
        imap_alerts();
        if ($c === false) {
            if (self::isConnectionProblem($errors)) {
                throw new ApiError(502, 'mailbox_unavailable', 'Could not connect to the mail server.');
            }
            throw new ApiError(502, 'mailbox_auth_failed', 'The mail server did not accept the login.');
        }
        // After a failed SELECT, c-client can return a connection with no mailbox selected.
        $check = @imap_check($c);
        if ($check === false || str_contains((string) $check->Mailbox, '<no_mailbox>')) {
            @imap_close($c);
            imap_errors();
            throw new ApiError(404, 'folder_not_found', 'No such folder.');
        }
        return new self($c, $server, $folder);
    }

    /** Unrecognised errors count as login failures, so odd wording cannot bypass the lockout. */
    private static function isConnectionProblem(string $errors): bool
    {
        if (stripos($errors, '[UNAVAILABLE]') !== false) {
            return true;
        }
        return preg_match('/AUTHENTICATIONFAILED|authentication failed|login failed|login failures/i', $errors) !== 1
            && preg_match("/can't connect|connection (?:failed|refused|broken|reset|timed)|no such host|unable to create|TLS|SSL|certificate|timed? ?out|\\[CLOSED\\]/i", $errors) === 1;
    }

    /** UTF-8 to the modified UTF-7 used for IMAP folder names. */
    public static function encode(string $folder): string
    {
        if (preg_match('/^[\x20-\x7e]*$/D', $folder) === 1) {
            return str_replace('&', '&-', $folder);
        }
        if (!function_exists('mb_convert_encoding')) {
            throw new ApiError(400, 'invalid_parameter', 'Non-ASCII folder names need the PHP mbstring extension.');
        }
        return mb_convert_encoding($folder, 'UTF7-IMAP', 'UTF-8');
    }

    public static function decode(string $folder): string
    {
        return function_exists('mb_convert_encoding')
            ? mb_convert_encoding($folder, 'UTF-8', 'UTF7-IMAP')
            : str_replace('&-', '&', $folder);
    }

    private static function failed(): ApiError
    {
        imap_errors();
        return new ApiError(502, 'mailbox_error', 'The mail server returned an error.');
    }

    private static function gone(): ApiError
    {
        return new ApiError(404, 'message_not_found', 'No such message in this folder.');
    }

    private function msgno(int $uid): int
    {
        return @imap_msgno($this->c, $uid) ?: throw self::gone();
    }

    public function status(): array
    {
        $s = @imap_status($this->c, $this->server . self::encode($this->folder), SA_ALL);
        if ($s === false) {
            throw self::failed();
        }
        return ['uidvalidity' => (int) $s->uidvalidity, 'uidnext' => (int) $s->uidnext, 'messages' => (int) $s->messages, 'unseen' => (int) $s->unseen];
    }

    public function folders(bool $counts): array
    {
        $boxes = @imap_getmailboxes($this->c, $this->server, '*');
        if ($boxes === false) {
            throw self::failed();
        }
        $out = [];
        foreach ($boxes as $b) {
            $wire = (string) preg_replace('/^\{[^}]*\}/', '', $b->name);
            $f = [
                'name' => self::decode($wire),
                'delimiter' => (string) $b->delimiter,
                'selectable' => ((int) $b->attributes & LATT_NOSELECT) === 0,
            ];
            if ($counts && $f['selectable'] && count($out) < 100) {
                $s = @imap_status($this->c, $this->server . $wire, SA_ALL);
                if ($s !== false) {
                    $f += ['messages' => (int) $s->messages, 'unseen' => (int) $s->unseen, 'uidvalidity' => (int) $s->uidvalidity, 'uidnext' => (int) $s->uidnext];
                }
            }
            $out[] = $f;
        }
        usort($out, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));
        return $out;
    }

    public function search(string $criteria): array
    {
        imap_errors();
        $ascii = preg_match('/^[\x20-\x7e]*$/D', $criteria) === 1;
        $r = @imap_search($this->c, $criteria, SE_UID, $ascii ? '' : 'UTF-8');
        if ($r === false) {
            // false means both "no match" and "failed"; only the error stack tells them apart
            return (imap_errors() ?: []) === [] ? [] : throw self::failed();
        }
        return array_map('intval', $r);
    }

    public function overview(array $uids): array
    {
        if ($uids === []) {
            return [];
        }
        $rows = @imap_fetch_overview($this->c, implode(',', $uids), FT_UID);
        if ($rows === false) {
            throw self::failed();
        }
        imap_errors();
        $out = [];
        foreach ($rows as $o) {
            $out[(int) $o->uid] = [
                'uid' => (int) $o->uid,
                'from' => (string) ($o->from ?? ''),
                'to' => (string) ($o->to ?? ''),
                'subject' => (string) ($o->subject ?? ''),
                'date' => (string) ($o->date ?? ''),
                'udate' => (int) ($o->udate ?? 0),
                'size' => (int) ($o->size ?? 0),
                'seen' => (bool) ($o->seen ?? false),
                'flagged' => (bool) ($o->flagged ?? false),
                'answered' => (bool) ($o->answered ?? false),
                'deleted' => (bool) ($o->deleted ?? false),
            ];
        }
        return $out;
    }

    public function header(int $uid): string
    {
        $this->msgno($uid);
        $h = @imap_fetchheader($this->c, $uid, FT_UID);
        return $h === false ? throw self::failed() : $h;
    }

    public function structure(int $uid): array
    {
        $this->msgno($uid);
        $s = @imap_fetchstructure($this->c, $uid, FT_UID);
        return $s === false ? throw self::failed() : self::node($s, 0);
    }

    private static function node(object $s, int $depth): array
    {
        $params = static function (mixed $list): array {
            $out = [];
            foreach (is_array($list) ? $list : [] as $p) {
                $out[strtolower((string) $p->attribute)] = (string) $p->value;
            }
            return $out;
        };
        return [
            'type' => self::TYPES[(int) ($s->type ?? 0)] ?? 'other',
            'subtype' => strtolower((string) ($s->subtype ?? 'plain')),
            'encoding' => self::ENCODINGS[(int) ($s->encoding ?? 0)] ?? 'none',
            'bytes' => (int) ($s->bytes ?? 0),
            'params' => $params($s->parameters ?? null),
            'disposition' => strtolower((string) ($s->disposition ?? '')),
            'dparams' => $params($s->dparameters ?? null),
            'parts' => $depth < 20 ? array_map(static fn (object $p): array => self::node($p, $depth + 1), array_values((array) ($s->parts ?? []))) : [],
        ];
    }

    public function part(int $uid, string $section): string
    {
        $this->msgno($uid);
        $b = @imap_fetchbody($this->c, $uid, $section, FT_UID | FT_PEEK);
        return $b === false ? throw self::failed() : $b;
    }

    /** imap_savebody() hands the data to the stream in small blocks as it arrives. */
    public function savePart(int $uid, string $section, $stream): void
    {
        $this->msgno($uid);
        if (!@imap_savebody($this->c, $stream, $uid, $section, FT_UID | FT_PEEK)) {
            throw self::failed();
        }
    }

    public function raw(int $uid): string
    {
        $body = @imap_body($this->c, $uid, FT_UID | FT_PEEK);
        return $this->header($uid) . ($body === false ? throw self::failed() : $body);
    }

    public function setFlag(int $uid, string $flag, bool $on): void
    {
        if (!in_array($flag, ['\\Seen', '\\Flagged'], true)) {
            throw new \LogicException('flag not allowed');
        }
        $this->msgno($uid);
        $ok = $on
            ? @imap_setflag_full($this->c, (string) $uid, $flag, ST_UID)
            : @imap_clearflag_full($this->c, (string) $uid, $flag, ST_UID);
        if (!$ok) {
            throw self::failed();
        }
    }

    /**
     * ext-imap moves by COPY + \Deleted + EXPUNGE, and EXPUNGE removes every message marked
     * \Deleted in the folder. ext-imap offers neither UID MOVE (RFC 6851) nor UID EXPUNGE
     * (RFC 4315), so two guards stand in for them:
     *  1. refuse when another client has left messages marked deleted (before anything changes);
     *  2. after the copy has marked our message, look again, and if any other message is marked
     *     deleted now, do not expunge: take our mark off and report that the copy was made but
     *     the original stays.
     * What remains is the gap between guard 2 and the EXPUNGE, a few milliseconds on localhost.
     */
    public function move(int $uid, string $toFolder): void
    {
        $this->msgno($uid);
        if ($this->search('DELETED') !== []) {
            throw new ApiError(409, 'folder_has_deleted_messages',
                'The folder holds messages marked deleted but not yet expunged. Moving would remove them permanently, so it was refused.');
        }
        if (!@imap_mail_move($this->c, (string) $uid, self::encode($toFolder), CP_UID)) {
            throw self::failed();
        }
        if (array_diff($this->search('DELETED'), [$uid]) !== []) {
            @imap_undelete($this->c, (string) $uid, FT_UID);
            imap_errors();
            throw new ApiError(409, 'move_incomplete',
                'Another program marked messages deleted during the move. The message was copied to the destination but not removed from the source, so nothing was expunged.');
        }
        @imap_expunge($this->c);
        imap_errors();
    }

    public function close(): void
    {
        @imap_close($this->c);          // without CL_EXPUNGE: closing never removes messages
        imap_errors();
        imap_alerts();
    }
}
