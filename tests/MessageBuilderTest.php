<?php
declare(strict_types=1);

use MailApi\ApiError;
use MailApi\MessageBuilder;
use MailApi\SendRequest;

$mk = static fn (array $extra = []): SendRequest => SendRequest::parse($extra + ['to' => 'a@example.net', 'subject' => 'Hello', 'text' => 'Body'], 10, 262144);
/** @return array{0:array<string,string>,1:string} unfolded headers (lower-case names) and body */
$split = static function (string $m): array {
    [$head, $body] = explode("\r\n\r\n", $m, 2);
    $h = [];
    foreach (explode("\r\n", (string) preg_replace('/\r\n[ \t]+/', ' ', $head)) as $line) {
        [$k, $v] = explode(': ', $line, 2);
        $h[strtolower($k)] = $v;
    }
    return [$h, $body];
};
$build = static fn (SendRequest $r, string $from = 'pub@example.com'): array => MessageBuilder::build($r, $from, 1767225600, '=_bnd', 'abcd');

T::test('MIME: plain text, headers, CRLF only, generated Message-ID and Date', static function () use ($mk, $split, $build): void {
    $b = $build($mk(['cc' => ['c@example.net'], 'bcc' => ['hidden@example.net'], 'reply_to' => 'r@example.net']));
    [$h, $body] = $split($b['message']);
    T::same('<abcd@example.com>', $b['message_id']);
    T::same(['date', 'from', 'to', 'cc', 'reply-to', 'subject', 'message-id', 'mime-version', 'content-type', 'content-transfer-encoding'], array_keys($h));
    T::same('Thu, 01 Jan 2026 00:00:00 +0000', $h['date']);
    T::same('pub@example.com', $h['from']);
    T::same('a@example.net', $h['to']);
    T::same('c@example.net', $h['cc']);
    T::same('r@example.net', $h['reply-to']);
    T::same('1.0', $h['mime-version']);
    T::same('text/plain; charset=utf-8', $h['content-type']);
    T::same('quoted-printable', $h['content-transfer-encoding']);
    T::same("Body\r\n", $body);
    T::lacks('hidden@example.net', $b['message']);
    T::lacks('Bcc', $b['message']);
    T::same(0, preg_match('/(?<!\r)\n|\r(?!\n)/', $b['message']), 'only CRLF');
});

T::test('MIME: random Message-ID uses the From domain and is unique', static function () use ($mk): void {
    $a = MessageBuilder::build($mk(), 'pub@Example.COM', time());
    $b = MessageBuilder::build($mk(), 'pub@Example.COM', time());
    T::same(1, preg_match('/^<[0-9a-f]{32}@Example\.COM>$/D', $a['message_id']));
    T::true($a['message_id'] !== $b['message_id']);
    T::has('Message-ID: ' . $a['message_id'], $a['message']);
});

T::test('MIME: text and html make multipart/alternative, plain first', static function () use ($mk, $split, $build): void {
    $b = $build($mk(['text' => "plain é\n.dot", 'html' => '<p>html <b>é</b></p>']));
    [$h, $body] = $split($b['message']);
    T::same('multipart/alternative; boundary="=_bnd"', $h['content-type']);
    $parts = explode('--=_bnd', $body);
    T::same(4, count($parts));
    T::has('Content-Type: text/plain; charset=utf-8', $parts[1]);
    T::has('plain =C3=A9', $parts[1]);
    T::has('Content-Type: text/html; charset=utf-8', $parts[2]);
    T::has('<p>html <b>=C3=A9</b></p>', $parts[2]);
    T::same("--\r\n", $parts[3]);
});

T::test('MIME: html only gets a generated plain-text part', static function () use ($mk, $build): void {
    $b = $build($mk(['text' => null, 'html' => '<h1>Title</h1><p>Hello <a href="https://example.net/x">there</a></p><script>evil()</script>']));
    T::has('multipart/alternative', $b['message']);
    [$plain, $html] = array_slice(explode('--=_bnd', $b['message']), 1, 2);
    T::has('Title', $plain);
    T::has('Hello there', $plain);
    T::lacks('evil()', $plain);
    T::has('<h1>Title</h1>', $html);
    T::true(strpos($b['message'], 'text/plain') < strpos($b['message'], 'text/html'));
});

T::test('MIME: quoted-printable round-trips non-ASCII and long lines', static function () use ($mk, $split, $build): void {
    $text = str_repeat('Grüße, 你好 ', 40) . "\nsecond line  \nthird";
    [, $body] = $split($build($mk(['text' => $text]))['message']);
    T::same(str_replace("\n", "\r\n", $text) . "\r\n", quoted_printable_decode($body));
    foreach (explode("\r\n", $body) as $l) {
        T::true(strlen($l) <= 76, 'QP line length');
    }
});

T::test('MIME: RFC 2047 subject and from_name; quoting of specials', static function () use ($mk, $split, $build): void {
    $subject = 'Grüße aus Köln — ' . str_repeat('lange ', 20) . '你好';
    $b = $build($mk(['subject' => $subject, 'from_name' => 'Zoë "Z" Müller']));
    [$h] = $split($b['message']);
    T::lacks('Grüße', $b['message']);
    T::same(1, preg_match('/^(=\?UTF-8\?B\?[A-Za-z0-9+\/=]+\?= ?)+$/D', $h['subject']));
    T::same($subject, iconv_mime_decode('Subject: ' . $h['subject'], 0, 'UTF-8') === false ? '' : substr(iconv_mime_decode('Subject: ' . $h['subject'], 0, 'UTF-8'), 9));
    T::same('Zoë "Z" Müller <pub@example.com>', iconv_mime_decode($h['from'], 0, 'UTF-8'));
    foreach (explode("\r\n", $b['message']) as $l) {
        T::true(strlen($l) <= 78, "line length: $l");
    }
    // ASCII names: bare when atoms only, quoted when specials appear
    T::has("From: Clay Smith <pub@example.com>\r\n", $build($mk(['from_name' => 'Clay Smith']))['message']);
    T::has('From: "Smith, Clay (Pub)" <pub@example.com>', $build($mk(['from_name' => 'Smith, Clay (Pub)']))['message']);
    T::has('From: "Say \"hi\" \\\\ now" <pub@example.com>', $build($mk(['from_name' => 'Say "hi" \\ now']))['message']);
    T::has('From: "J. R. Roe" <pub@example.com>', $build($mk(['from_name' => 'J. R. Roe']))['message']);
    T::has("Subject: Plain ASCII subject\r\n", $build($mk(['subject' => 'Plain ASCII subject']))['message']);
});

T::test('MIME: reply threading headers and folding of long lists', static function () use ($mk, $split, $build): void {
    $to = array_map(static fn (int $i): string => "recipient-number-$i@example.net", range(1, 9));
    $b = $build($mk(['to' => $to, 'in_reply_to' => '<orig@example.net>', 'references' => ['<a@example.net>', '<b@example.net>']]));
    [$h] = $split($b['message']);
    T::same('<orig@example.net>', $h['in-reply-to']);
    T::same('<a@example.net> <b@example.net>', $h['references']);
    T::same(implode(', ', $to), $h['to']);
    foreach (explode("\r\n", explode("\r\n\r\n", $b['message'])[0]) as $l) {
        T::true(strlen($l) <= 78, "header line length: $l");
    }
    T::same('<a@example.net> <b@example.net>', $split($build($mk(['references' => '<a@example.net>  <b@example.net>']))['message'])[0]['references']);
});

T::test('MIME: a text that contains the boundary does not break the structure', static function () use ($mk): void {
    $b = MessageBuilder::build($mk(['text' => 'x --=_bnd y', 'html' => '<p>x</p>']), 'pub@example.com', time(), '=_bnd', 'id');
    T::same(0, preg_match('/boundary="=_bnd"/', $b['message']));
});

T::test('input checks: addresses are plain ASCII, one address each', static function (): void {
    foreach (['a@example.net', 'first.last+tag@sub.example.co.uk', "o'brien@example.net", 'x_y-z@e-x.org'] as $ok) {
        T::true(SendRequest::address($ok), $ok);
    }
    foreach (['Name <a@example.net>', '<a@example.net>', 'a@example.net, b@example.net', 'a@b', 'a b@example.net', 'ü@example.net', 'a@exämple.net',
        '"quoted"@example.net', 'a@example.net>', '.a@example.net', 'a..b@example.net', 'a.@example.net', "a@example.net\r\nBcc: x@y.com", "a@example.net\n", 'a@example.net;b@example.net',
        'a@[127.0.0.1]', '', str_repeat('a', 65) . '@example.net', 'a(comment)@example.net', 'a@exa mple.net'] as $bad) {
        T::true(!SendRequest::address($bad), json_encode($bad));
    }
    T::true(!SendRequest::address(['a@example.net']) && !SendRequest::address(null) && !SendRequest::address(12));
});

T::test('input checks: invalid UTF-8 and control characters in bodies', static function () use ($mk): void {
    T::error(422, 'validation_failed', static fn () => $mk(['text' => "bad \xff byte"]));
    T::error(422, 'validation_failed', static fn () => $mk(['html' => "<p>\xc3\x28</p>"]));
    T::error(422, 'validation_failed', static fn () => $mk(['text' => "nul\0byte"]));
    T::error(422, 'validation_failed', static fn () => $mk(['subject' => "bad \xff"]));
    $ok = $mk(['text' => "tabs\tand\r\nlines\n"]);
    T::same("tabs\tand\r\nlines\n", $ok->text);
});
