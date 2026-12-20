<?php
declare(strict_types=1);

use MailApi\ApiError;
use MailApi\Config;
use MailApi\Request;
use MailApi\Response;
use MailApi\SendGate;

$sx = static function (int $status, ?string $code, Response $r, string $note = ''): array {
    T::same([$status, $code], [$r->status, $r->data['error']['code'] ?? null], $note . ' ' . json_encode($r->data));
    return $r->data;
};
$base = ['account' => 'one', 'to' => 'a@example.net', 'subject' => 'Hi', 'text' => 'Hello'];
const SEND = ['list', 'read', 'send'];

T::test('send: 200 with the documented answer; From is the account address; stored password used', static function () use ($sx, $base): void {
    $r = new Rig([], SEND);
    $d = $sx(200, null, $r->post('/v1/message/send', $base + ['cc' => ['c@example.net'], 'bcc' => 'b@example.net']));
    T::same(['ok', 'message_id', 'from', 'accepted', 'sent_at', 'request_id'], array_keys($d));
    T::same(true, $d['ok']);
    T::same('one@example.com', $d['from']);
    T::same(['a@example.net', 'c@example.net', 'b@example.net'], $d['accepted']);
    T::same(1, preg_match('/^<[0-9a-f]{32}@example\.com>$/D', $d['message_id']));
    T::same(1, preg_match('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\dZ$/D', $d['sent_at']));
    T::same(1, count($r->out->sent));
    $s = $r->out->sent[0];
    T::same(['one@example.com', 'FAKEPASS', 'one@example.com', ['a@example.net', 'c@example.net', 'b@example.net']], [$s['username'], $s['password'], $s['from'], $s['recipients']]);
    T::same(['host' => 'localhost', 'port' => 465, 'timeout' => 15, 'verify' => false, 'helo' => ''], $s['conn']);
    T::has("From: one@example.com\r\n", $s['message']);
    T::has('Message-ID: ' . $d['message_id'], $s['message']);
    T::lacks('b@example.net', $s['message']);               // bcc never in headers
    T::same([], $r->opens, 'sending opens no IMAP session');
});

T::test('send: duplicate recipients are sent once', static function () use ($sx, $base): void {
    $r = new Rig([], SEND);
    $d = $sx(200, null, $r->post('/v1/message/send', ['to' => ['a@example.net', 'A@Example.net'], 'bcc' => ['a@example.net']] + $base));
    T::same(['a@example.net'], $d['accepted']);
});

T::test('send: a client-supplied from is refused, and so is every other unknown field', static function () use ($sx, $base): void {
    $r = new Rig([], SEND);
    $sx(422, 'from_not_allowed', $r->post('/v1/message/send', $base + ['from' => 'ceo@example.com']));
    $sx(422, 'from_not_allowed', $r->post('/v1/message/send', $base + ['from' => 'one@example.com']), 'even the right one');
    $sx(422, 'from_not_allowed', $r->post('/v1/message/send', $base + ['from' => null]));
    foreach (['sender', 'return_path', 'headers', 'attachments', 'Bcc', 'envelope_from', 'folder', 'password'] as $f) {
        $sx(422, 'unknown_field', $r->post('/v1/message/send', $base + [$f => 'x']), $f);
    }
    T::same(0, $r->out->calls);
});

T::test('send: scope and account are enforced before anything is looked at or sent', static function () use ($sx, $base): void {
    $r = new Rig([], ['list', 'read', 'seen', 'flag', 'move']);
    $sx(403, 'scope_denied', $r->post('/v1/message/send', $base));
    $sx(403, 'scope_denied', $r->post('/v1/message/send', []), 'no body needed to be denied');
    $default = new Rig();
    $sx(403, 'scope_denied', $default->post('/v1/message/send', $base), 'a default token');
    $r = new Rig([], SEND, ['one']);
    $sx(403, 'account_denied', $r->post('/v1/message/send', ['account' => 'two'] + $base));
    $sx(403, 'account_denied', $r->post('/v1/message/send', ['account' => 'other'] + $base));
    $sx(403, 'account_denied', $r->post('/v1/message/send', ['account' => 'nonexistent'] + $base));
    $sx(403, 'account_denied', $r->post('/v1/message/send', ['account' => 'two', 'from' => 'x@y.com']), 'access before validation');
    $sx(422, 'validation_failed', $r->post('/v1/message/send', ['to' => 'a@example.net']), 'account missing');
    $sx(422, 'validation_failed', $r->post('/v1/message/send', ['account' => ['one']] + $base));
    T::same(0, $r->out->calls + $default->out->calls);
});

T::test('send: wrong method, plain HTTP, bad token, query string, media type', static function () use ($sx, $base): void {
    $r = new Rig([], SEND);
    $sx(405, 'method_not_allowed', $r->get('/v1/message/send'));
    $sx(403, 'https_required', $r->post('/v1/message/send', $base, [], ['HTTPS' => 'off']));
    $sx(401, 'unauthorized', $r->post('/v1/message/send', $base, [], ['HTTP_AUTHORIZATION' => 'Bearer nope']));
    $sx(400, 'invalid_parameter', $r->post('/v1/message/send', $base, ['subject' => 'x']));
    $sx(415, 'unsupported_media_type', $r->kernel->handle(new Request('POST', '/v1/message/send', [], '{}', ['HTTPS' => 'on', 'HTTP_AUTHORIZATION' => 'Bearer ' . $r->token()])));
    $sx(400, 'invalid_json', $r->kernel->handle(new Request('POST', '/v1/message/send', [], "{\"text\":\"\xff\"}", ['HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $r->token()])));
    T::same(0, $r->out->calls);
});

T::test('delete stays reserved: no endpoint, cannot be a token action', static function () use ($sx): void {
    $r = new Rig([], SEND);
    $sx(404, 'not_found', $r->post('/v1/message/delete', ['account' => 'one', 'uid' => 1]));
    $sx(404, 'not_found', $r->post('/v1/message/expunge', []));
    $threw = false;
    try {
        new Rig([], ['list', 'delete']);
    } catch (RuntimeException) {
        $threw = true;
    }
    T::true($threw, 'a token holding delete is not loadable');
    T::same(['delete'], MailApi\Scopes::RESERVED);
});

T::test('send: read_only_mode refuses every send', static function () use ($sx, $base): void {
    $r = new Rig(['read_only_mode' => true], SEND);
    $d = $sx(403, 'read_only_mode', $r->post('/v1/message/send', $base));
    T::lacks('Hello', json_encode($d));
    T::same(0, $r->out->calls);
    $sx(403, 'scope_denied', (new Rig(['read_only_mode' => true], ['list']))->post('/v1/message/send', $base), 'scope is checked first');
});

T::test('send: header injection is refused in every header field', static function () use ($sx, $base): void {
    $r = new Rig(['rate_per_minute' => 600], SEND);
    $evil = ["x\r\nBcc: evil@example.net", "x\nBcc: evil@example.net", "x\rBcc: evil@example.net", "x\0y", "x\x0by", "x\x7fy", "x\u{0085}y", "x\u{2028}y", "x\ty"];
    $fields = [
        'subject' => static fn (string $v): array => ['subject' => $v],
        'from_name' => static fn (string $v): array => ['from_name' => $v],
        'to' => static fn (string $v): array => ['to' => "a@example.net$v"],
        'to list' => static fn (string $v): array => ['to' => ["a@example.net$v"]],
        'cc' => static fn (string $v): array => ['cc' => ["a@example.net$v"]],
        'bcc' => static fn (string $v): array => ['bcc' => ["a@example.net$v"]],
        'reply_to' => static fn (string $v): array => ['reply_to' => "a@example.net$v"],
        'in_reply_to' => static fn (string $v): array => ['in_reply_to' => "<a@example.net>$v"],
        'references' => static fn (string $v): array => ['references' => ["<a@example.net>$v"]],
        'references string' => static fn (string $v): array => ['references' => "<a@example.net>$v"],
    ];
    foreach ($fields as $name => $make) {
        foreach ($evil as $v) {
            $d = $r->post('/v1/message/send', $make($v) + $base);
            T::same(422, $d->status, "$name " . json_encode($v) . ' ' . json_encode($d->data));
            T::same('validation_failed', $d->data['error']['code']);
        }
    }
    T::same(0, $r->out->calls, 'nothing reached the transport');
    // the same text in the BODY is just text
    $sx(200, null, $r->post('/v1/message/send', ['text' => "line\r\nBcc: not-a-header@example.net\r\n"] + $base));
    $m = $r->out->sent[0]['message'];
    T::lacks('not-a-header', substr($m, 0, (int) strpos($m, "\r\n\r\n")));
    T::has('not-a-header', $m);
});

T::test('send: validation of fields', static function () use ($sx, $base): void {
    $r = new Rig(['rate_per_minute' => 600], SEND);
    $bad = [
        ['to' => []], ['to' => ''], ['to' => 5], ['to' => ['a@example.net', 5]], ['to' => ['k' => 'a@example.net']], ['to' => 'Name <a@example.net>'],
        ['to' => 'a@example.net,b@example.net'], ['cc' => 'bad'], ['bcc' => [['a@example.net']]], ['reply_to' => 'x'], ['reply_to' => array_fill(0, 6, 'r@example.net')],
        ['subject' => ''], ['subject' => '   '], ['subject' => 5], ['subject' => str_repeat('a', 251)], ['subject' => ['x']],
        ['text' => ['x']], ['text' => 5], ['html' => false],
        ['text' => '', 'html' => ''], ['text' => null],
        ['from_name' => 7], ['from_name' => str_repeat('n', 101)],
        ['in_reply_to' => 'not-an-id'], ['in_reply_to' => '<a b@example.net>'], ['references' => 'plain'], ['references' => array_fill(0, 21, '<a@example.net>')], ['references' => [5]],
    ];
    foreach ($bad as $i => $change) {
        $d = $r->post('/v1/message/send', $change + $base);
        T::same(422, $d->status, "case $i " . json_encode($change) . json_encode($d->data));
    }
    $noTo = $base;
    unset($noTo['to']);
    $sx(422, 'validation_failed', $r->post('/v1/message/send', $noTo));
    $noSubject = $base;
    unset($noSubject['subject']);
    $sx(422, 'validation_failed', $r->post('/v1/message/send', $noSubject));
    $noBody = $base;
    unset($noBody['text']);
    $sx(422, 'validation_failed', $r->post('/v1/message/send', $noBody));
    $sx(200, null, $r->post('/v1/message/send', $noBody + ['html' => '<p>only html</p>']));
    $sx(200, null, $r->post('/v1/message/send', $base + ['html' => '<p>and html</p>', 'from_name' => 'Clay', 'in_reply_to' => '<x@example.net>', 'references' => '<x@example.net> <y@example.net>', 'reply_to' => ['r@example.net']]));
    // error messages name the field but never repeat the value
    $d = $sx(422, 'validation_failed', $r->post('/v1/message/send', ['to' => 'SECRETVALUE'] + $base));
    T::lacks('SECRETVALUE', json_encode($d));
    T::has('to', $d['error']['message']);
    T::same(2, $r->out->calls);
});

T::test('send: recipient and size limits', static function () use ($sx, $base): void {
    $r = new Rig(['max_recipients' => 3], SEND);
    $sx(200, null, $r->post('/v1/message/send', ['to' => ['a@example.net', 'b@example.net'], 'cc' => ['c@example.net']] + $base), 'exactly at the limit');
    $d = $sx(422, 'too_many_recipients', $r->post('/v1/message/send', ['to' => ['a@example.net', 'b@example.net'], 'cc' => ['c@example.net'], 'bcc' => ['d@example.net']] + $base), 'counted across to+cc+bcc');
    T::has('3', $d['error']['message']);
    $sx(422, 'too_many_recipients', $r->post('/v1/message/send', ['to' => 'a@example.net', 'bcc' => ['b@example.net', 'c@example.net', 'd@example.net']] + $base));
    $sx(422, 'too_many_recipients', $r->post('/v1/message/send', ['to' => ['a@example.net', 'a@example.net', 'a@example.net', 'a@example.net']] + $base), 'duplicates count too');
    T::same(1, $r->out->calls);
    $default = new Rig([], SEND);
    $many = array_map(static fn (int $i): string => "u$i@example.net", range(1, 10));
    $sx(200, null, $default->post('/v1/message/send', ['to' => $many] + $base), 'default is 10');
    $sx(422, 'too_many_recipients', $default->post('/v1/message/send', ['to' => [...$many, 'u11@example.net']] + $base));

    $r = new Rig(['max_send_bytes' => 2048], SEND);
    $sx(200, null, $r->post('/v1/message/send', ['text' => str_repeat('x', 2048)] + $base), 'exactly at the limit');
    $sx(413, 'too_large', $r->post('/v1/message/send', ['text' => str_repeat('x', 2049)] + $base));
    $sx(413, 'too_large', $r->post('/v1/message/send', ['text' => str_repeat('x', 1500), 'html' => str_repeat('y', 600)] + $base), 'text and html together');
    $sx(413, 'too_large', $r->post('/v1/message/send', ['text' => str_repeat('é', 1100)] + $base), 'bytes, not characters');
    $sx(413, 'too_large', $r->post('/v1/message/send', ['text' => str_repeat('x', 20000)] + $base), 'beyond the JSON allowance');
    T::same(1, $r->out->calls);
    $big = new Rig([], SEND);
    $sx(200, null, $big->post('/v1/message/send', ['text' => str_repeat("line of text\n", 20000)] + $base), '~260 KB through the HTTP layer');
    $sx(413, 'too_large', $big->post('/v1/message/send', ['text' => str_repeat('x', 262145)] + $base));
    $sx(413, 'too_large', $big->post('/v1/message/send', ['text' => str_repeat('x', 3 * 262144 + 20000)] + $base), 'the request body itself is capped');
});

T::test('send: client mode needs X-Mailbox-Password; stored mode refuses one', static function () use ($sx, $base): void {
    $r = new Rig([], SEND, ['one', 'two'], false, ['one']);
    $sx(400, 'mailbox_password_required', $r->post('/v1/message/send', $base));
    T::same(0, $r->out->calls);
    $sx(200, null, $r->post('/v1/message/send', $base, [], ['HTTP_X_MAILBOX_PASSWORD' => 'CLIENTPW']));
    T::same(['one@example.com', 'CLIENTPW'], [$r->out->sent[0]['username'], $r->out->sent[0]['password']]);
    $sx(400, 'invalid_parameter', $r->post('/v1/message/send', $base, [], ['HTTP_X_MAILBOX_PASSWORD' => "bad\r\npw"]));
    $sx(400, 'password_not_accepted', $r->post('/v1/message/send', ['account' => 'two'] + $base, [], ['HTTP_X_MAILBOX_PASSWORD' => 'CLIENTPW']));
    $sx(200, null, $r->post('/v1/message/send', ['account' => 'two'] + $base));
    T::same('FAKEPASS', $r->out->sent[1]['password']);
    // the password is gone after the request
    $sx(400, 'mailbox_password_required', $r->post('/v1/message/send', $base));
    // a wrong X-Mailbox-Password for a different spelling is not picked up
    $sx(400, 'mailbox_password_required', $r->post('/v1/message/send', $base, [], ['HTTP_X_MAIL_PASSWORD' => 'CLIENTPW']));
    T::lacks('CLIENTPW', $r->disk());
});

T::test('send: hourly budgets per mailbox and per token; failed sends count; validation errors do not', static function () use ($sx, $base): void {
    $r = new Rig(['max_sends_per_account_hour' => 2, 'max_sends_per_token_hour' => 100], SEND);
    $sx(200, null, $r->post('/v1/message/send', $base));
    $sx(422, 'validation_failed', $r->post('/v1/message/send', ['subject' => ''] + $base), 'invalid requests are free');
    $r->out->error = new ApiError(502, 'smtp_connect_failed', 'Could not connect to the mail server.');
    $sx(502, 'smtp_connect_failed', $r->post('/v1/message/send', $base), 'a failed attempt is passed through');
    $r->out->error = null;
    $d = $sx(429, 'send_budget_exhausted', $r->post('/v1/message/send', $base), 'the failed attempt counted');
    T::true($d['error']['retry_after'] > 0 && $d['error']['retry_after'] <= 3600);
    T::has('mailbox', $d['error']['message']);
    $sx(200, null, $r->post('/v1/message/send', ['account' => 'two'] + $base), 'another mailbox has its own budget');
    T::same(3, $r->out->calls, 'the blocked send never reached the transport');

    $t = new Rig(['max_sends_per_account_hour' => 100, 'max_sends_per_token_hour' => 2], SEND);
    $sx(200, null, $t->post('/v1/message/send', $base));
    $sx(200, null, $t->post('/v1/message/send', ['account' => 'two'] + $base));
    $d = $sx(429, 'send_budget_exhausted', $t->post('/v1/message/send', ['account' => 'one'] + $base));
    T::has('token', $d['error']['message']);
    T::same(2, $t->out->calls);
    // the limit is on sends only: reading still works
    $sx(200, null, $t->get('/v1/accounts'));
    // a blocked send is logged for the audit trail, not dropped into the stranger log
    T::has('send_budget_exhausted', $t->log());
});

T::test('send: SMTP password rejections pause sending for that mailbox', static function () use ($sx, $base): void {
    $r = new Rig(['max_send_auth_failures_hour' => 2], SEND);
    $r->out->error = new ApiError(502, 'smtp_auth_failed', 'The mail server did not accept the mailbox login.');
    $sx(502, 'smtp_auth_failed', $r->post('/v1/message/send', $base));
    $sx(502, 'smtp_auth_failed', $r->post('/v1/message/send', $base));
    $r->out->error = null;
    $d = $sx(503, 'smtp_auth_suspended', $r->post('/v1/message/send', $base), 'paused, even though the server would now accept');
    T::true($d['error']['retry_after'] > 0);
    T::same(2, $r->out->calls, 'no connection while paused');
    $sx(200, null, $r->post('/v1/message/send', ['account' => 'two'] + $base), 'other mailboxes are not affected');
    T::true(is_file($r->home . '/state/sendauth.json'), 'persisted in state/');
    // a paused request is not a send: it does not eat the budget
    $gate = new SendGate(Config::fromArray(['settings' => ['max_send_auth_failures_hour' => 2]]), $r->home);
    T::same([2, 2, 1], [$gate->failures('one'), $gate->count('acct:one'), $gate->count('acct:two')]);
    $gate->clearFailures('one');
    $sx(200, null, $r->post('/v1/message/send', $base), 'resumes after limits:clear-failures');
    // other SMTP errors do not count as password failures
    $o = new Rig(['max_send_auth_failures_hour' => 1], SEND);
    $o->out->error = new ApiError(502, 'smtp_tls_failed', 'x');
    $sx(502, 'smtp_tls_failed', $o->post('/v1/message/send', $base));
    $sx(502, 'smtp_tls_failed', $o->post('/v1/message/send', $base));
    $o->out->error = new ApiError(422, 'smtp_recipient_rejected', 'x');
    $sx(422, 'smtp_recipient_rejected', $o->post('/v1/message/send', $base));
});

T::test('send: SMTP errors pass through with their status; nothing from the server leaks', static function () use ($sx, $base): void {
    $r = new Rig([], SEND);
    foreach ([[502, 'smtp_connect_failed'], [502, 'smtp_tls_failed'], [502, 'smtp_protocol_error'], [502, 'smtp_timeout'], [422, 'smtp_recipient_rejected'], [422, 'smtp_sender_rejected'], [502, 'smtp_data_rejected']] as [$status, $code]) {
        $r->out->error = new ApiError($status, $code, 'Fixed message.');
        $d = $sx($status, $code, $r->post('/v1/message/send', $base));
        T::same('Fixed message.', $d['error']['message']);
    }
});

T::test('send: audit log has token, account, recipient count, Message-ID and outcome; no secrets', static function () use ($sx): void {
    $r = new Rig([], SEND, ['one', 'two'], false, ['one']);
    $secret = ['subject' => 'SECRET-SUBJECT-91', 'text' => 'SECRET-BODY-92', 'html' => '<p>SECRET-HTML-93</p>', 'from_name' => 'SECRET-NAME-94'];
    $to = ['to' => ['private.person@example.net', 'other.person@example.net'], 'cc' => ['cc.person@example.net']];
    $d = $sx(200, null, $r->post('/v1/message/send', ['account' => 'one'] + $secret + $to, [], ['HTTP_X_MAILBOX_PASSWORD' => 'CLIENTPW-95']));
    $r->out->error = new ApiError(502, 'smtp_auth_failed', 'x');
    $sx(502, 'smtp_auth_failed', $r->post('/v1/message/send', ['account' => 'two'] + $secret + $to));
    $lines = array_map(static fn (string $l): array => json_decode($l, true), array_filter(explode("\n", $r->log())));
    T::same(2, count($lines));
    [$ok, $failed] = $lines;
    T::same('send', $ok['endpoint']);
    T::same(['one', 200, 3, $d['message_id']], [$ok['account'], $ok['status'], $ok['rcpts'], $ok['message_id']]);
    T::same(1, preg_match('/^[a-f0-9]{12}$/D', $ok['token']));
    T::same(['two', 502, 'smtp_auth_failed', 3], [$failed['account'], $failed['status'], $failed['error'], $failed['rcpts']]);
    T::same(1, preg_match('/^<[0-9a-f]{32}@example\.com>$/D', $failed['message_id']), 'the generated id is logged for failures too');
    $everything = $r->log() . $r->disk();
    foreach (['SECRET-SUBJECT-91', 'SECRET-BODY-92', 'SECRET-HTML-93', 'SECRET-NAME-94', 'CLIENTPW-95', 'FAKEPASS', 'private.person', 'cc.person', $r->token()] as $needle) {
        T::lacks($needle, $everything);
    }
});

T::test('send: SMTP settings: per-mailbox host, TLS verification only relaxed for loopback', static function (): void {
    $acct = ['username' => 'pub@example.com', 'password' => 'FAKE'];
    $c = Config::fromArray(['accounts' => ['a' => $acct, 'b' => $acct + ['smtp_host' => 'mail.example.com', 'smtp_port' => 2465]]]);
    T::same(['host' => 'localhost', 'port' => 465, 'timeout' => 15, 'verify' => false, 'helo' => ''], $c->smtp('a'));
    T::same(['mail.example.com', 2465, true], [$c->smtp('b')['host'], $c->smtp('b')['port'], $c->smtp('b')['verify']], 'remote hosts are always verified');
    $c = Config::fromArray(['settings' => ['smtp_host' => 'mail.example.com', 'smtp_tls_verify' => false, 'smtp_timeout' => 5, 'smtp_helo_name' => 'web.example.com'], 'accounts' => ['a' => $acct, 'l' => $acct + ['smtp_host' => '127.0.0.1']]]);
    T::same(['mail.example.com', true, 5, 'web.example.com'], [$c->smtp('a')['host'], $c->smtp('a')['verify'], $c->smtp('a')['timeout'], $c->smtp('a')['helo']], 'smtp_tls_verify=false does not apply to a remote host');
    T::same(false, $c->smtp('l')['verify']);
    $c = Config::fromArray(['settings' => ['smtp_tls_verify' => true], 'accounts' => ['l' => $acct]]);
    T::same(true, $c->smtp('l')['verify']);
    foreach ([['smtp_port', 465, true], ['smtp_port', 25, false], ['smtp_port', 587, false], ['smtp_port', 0, false], ['smtp_port', 70000, false], ['smtp_port', '465', false],
        ['smtp_timeout', 2, false], ['smtp_timeout', 31, false], ['smtp_timeout', 30, true], ['max_recipients', 0, false], ['max_recipients', 51, false], ['max_recipients', 50, true],
        ['max_send_bytes', 1023, false], ['max_send_bytes', 1048577, false], ['max_sends_per_account_hour', 100, true], ['max_sends_per_account_hour', 101, false],
        ['max_sends_per_token_hour', 0, false], ['max_send_auth_failures_hour', 11, false], ['smtp_host', 'a b', false], ['smtp_host', 'mail.example.com', true], ['smtp_host', '', false],
        ['smtp_host', 'ssl://evil', false], ['smtp_tls_verify', 'yes', false], ['smtp_helo_name', '', true], ['smtp_helo_name', "x\r\ny", false]] as [$k, $v, $ok]) {
        $threw = false;
        try {
            Config::checkSetting($k, $v);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        T::same(!$ok, $threw, "$k=" . json_encode($v));
    }
    foreach (['smtp_host' => 'bad host', 'smtp_port' => 587] as $k => $v) {
        $threw = false;
        try {
            Config::fromArray(['accounts' => ['a' => $acct + [$k => $v]]]);
        } catch (RuntimeException) {
            $threw = true;
        }
        T::true($threw, "account $k");
    }
});

T::test('send: the real transport is used by default (no fake), and refuses to run without a reachable server', static function () use ($sx, $base): void {
    // A Kernel without an injected transport must build the real SmtpClient. Port 1 on loopback is closed.
    $home = T::dir();
    $t = MailApi\Auth::mint();
    $config = Config::fromArray([
        'settings' => ['smtp_port' => 1, 'smtp_timeout' => 3],
        'accounts' => ['one' => ['username' => 'one@example.com', 'password' => 'FAKEPASS']],
        'tokens' => [$t['id'] => ['hash' => $t['hash'], 'accounts' => ['one'], 'actions' => ['send']]],
    ]);
    $kernel = new MailApi\Kernel($config, $home);
    $res = $kernel->handle(new Request('POST', '/v1/message/send', [], (string) json_encode($base), ['HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $t['token']]));
    $sx(502, 'smtp_connect_failed', $res);
});

T::test('send: end to end through Kernel and the real SmtpClient against the TLS mock server', static function () use ($base): void {
    $server = SmtpServer::start(['user' => 'one@example.com', 'pass' => 'FAKEPASS']);
    $home = T::dir();
    $t = MailApi\Auth::mint();
    $config = Config::fromArray([
        'settings' => ['smtp_host' => '127.0.0.1', 'smtp_port' => $server->port, 'smtp_timeout' => 5, 'smtp_helo_name' => 'web.test'],
        'accounts' => ['one' => ['username' => 'one@example.com', 'password' => 'FAKEPASS']],
        'tokens' => [$t['id'] => ['hash' => $t['hash'], 'accounts' => ['one'], 'actions' => ['send']]],
    ]);
    $kernel = new MailApi\Kernel($config, $home);
    $res = $kernel->handle(new Request('POST', '/v1/message/send', [], (string) json_encode(['to' => 'a@example.net', 'bcc' => ['b@example.net'], 'subject' => 'Grüße', 'text' => ".dot first\nsecond"] + $base),
        ['HTTPS' => 'on', 'CONTENT_TYPE' => 'application/json', 'HTTP_AUTHORIZATION' => 'Bearer ' . $t['token']]));
    $seen = $server->finish();
    T::same(200, $res->status, json_encode($res->data));
    T::same(['one@example.com', 'FAKEPASS'], $seen['auth']['steps']);
    T::same('web.test', $seen['ehlo']);
    T::same('<one@example.com>', $seen['mail_from']);
    T::same(['a@example.net', 'b@example.net'], $seen['rcpt']);
    T::has("From: one@example.com\r\n", $seen['data']);
    T::has("\r\n..dot first", $seen['data'], 'dot-stuffed on the wire');
    T::lacks('b@example.net', $seen['data']);
    T::has('Message-ID: ' . $res->data['message_id'], $seen['data']);
});
