<?php
declare(strict_types=1);

/*
 * Optional List-Unsubscribe fields in GET /v1/messages and POST /v1/search (include_unsubscribe=1).
 * Runs after KernelTest.php (alphabetical file order), which defines Rig.
 */

use MailApi\Response;

/** A message whose header block carries the given extra header lines (each ending in CRLF). */
$withHeaders = static function (int $uid, string $extra): array {
    $m = FakeMailbox::message($uid, "m$uid", FakeMailbox::text('text', 'plain', 'b'), ['1' => 'b']);
    $m['header'] = "From: Sender <s@example.com>\r\nSubject: m$uid\r\n" . $extra . "\r\n";
    return $m;
};
$list = static fn (Rig $r, array $q = []): Response => $r->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '1'] + $q);
/** @return array<int,array> uid => content of each listed message */
$byUid = static function (Response $res): array {
    $out = [];
    foreach ($res->data['content']['messages'] ?? [] as $m) {
        $out[$m['meta']['uid']] = $m['content'];
    }
    return $out;
};

T::test('unsubscribe: off by default, no header is fetched', static function () use ($withHeaders, $byUid): void {
    $r = new Rig();
    $r->box->messages[1] = $withHeaders(1, "List-Unsubscribe: <https://u.example/x>\r\n");
    $res = $r->get('/v1/messages', ['account' => 'one']);
    T::same(200, $res->status);
    T::same(['from', 'to', 'subject', 'date_header'], array_keys($byUid($res)[1]));
    T::same([], $r->box->headerFetches);
    T::lacks('include_unsubscribe', $res->body());
    $r->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '0']);
    T::same([], $r->box->headerFetches, '=0 is the same as off');
});

T::test('unsubscribe: values and nulls, with PEEK-only access', static function () use ($withHeaders, $list, $byUid): void {
    $r = new Rig();
    $r->box->messages[1] = $withHeaders(1, "List-Unsubscribe: <https://u.example/unsub?id=1>,\r\n <mailto:u@example.com?subject=unsub>\r\nList-Unsubscribe-Post: List-Unsubscribe=One-Click\r\n");
    $r->box->messages[2] = $withHeaders(2, '');
    $r->box->messages[3] = $withHeaders(3, "List-Unsubscribe: <https://u.example/only-get>\r\n");
    $res = $list($r);
    $c = $byUid($res);
    T::same('<https://u.example/unsub?id=1>, <mailto:u@example.com?subject=unsub>', $c[1]['list_unsubscribe']);
    T::same('List-Unsubscribe=One-Click', $c[1]['list_unsubscribe_post']);
    T::same([null, null], [$c[2]['list_unsubscribe'], $c[2]['list_unsubscribe_post']]);
    T::same(['<https://u.example/only-get>', null], [$c[3]['list_unsubscribe'], $c[3]['list_unsubscribe_post']]);
    T::same(true, $res->data['metadata']['include_unsubscribe']);
    // listing opens the folder read-only (EXAMINE), reads headers only and never a body part or flag
    T::same(true, $r->opens[0][2], 'read-only open');
    T::same([], $r->box->bodyFetches);
    T::same([], $r->box->calls);
    T::same([3, 2, 1], $r->box->headerFetches);
    T::same(1, count($r->opens), 'still one login');
});

T::test('unsubscribe: also on POST /v1/search, and the scope stays list', static function () use ($withHeaders, $byUid): void {
    $r = new Rig([], ['list']);
    $r->box->messages[1] = $withHeaders(1, "List-Unsubscribe: <https://u.example/x>\r\n");
    $res = $r->post('/v1/search', ['account' => 'one', 'subject' => 'm', 'include_unsubscribe' => true]);
    T::same(200, $res->status);
    T::same('<https://u.example/x>', $byUid($res)[1]['list_unsubscribe']);
    T::same(400, $r->post('/v1/search', ['account' => 'one', 'include_unsubscribe' => 'yes'])->status);
    T::same(400, $r->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => 'maybe'])->status);
    $none = new Rig([], ['read']);
    T::same(403, $none->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '1'])->status);
    // the digest does not take the option
    T::same('invalid_parameter', $r->get('/v1/digest', ['include_unsubscribe' => '1'])->data['error']['code'] ?? null);
});

T::test('unsubscribe: cached lists never mix with and without', static function () use ($withHeaders, $list, $byUid): void {
    $r = new Rig();
    $r->box->messages[1] = $withHeaders(1, "List-Unsubscribe: <https://u.example/x>\r\n");
    $plain = $r->get('/v1/messages', ['account' => 'one']);
    T::same(false, $plain->data['metadata']['cached']);
    $with = $list($r);
    T::same(false, $with->data['metadata']['cached'], 'a different key, so a fresh read');
    T::same('<https://u.example/x>', $byUid($with)[1]['list_unsubscribe']);
    $again = $list($r);
    T::same([true, '<https://u.example/x>'], [$again->data['metadata']['cached'], $byUid($again)[1]['list_unsubscribe']]);
    $plain2 = $r->get('/v1/messages', ['account' => 'one']);
    T::same(true, $plain2->data['metadata']['cached']);
    T::lacks('list_unsubscribe', $plain2->body());
});

T::test('unsubscribe: redaction applies when it is on, and reveal needs its scope', static function () use ($withHeaders, $byUid): void {
    $token = 'abcdef0123456789abcdef0123';
    $hdr = "List-Unsubscribe: <https://u.example/unsubscribe?token=$token&reset=1>, <mailto:u@example.com>\r\n";
    $r = new Rig([], ['list', 'reveal_sensitive'], ['one', 'two'], true);
    $r->box->messages[1] = $withHeaders(1, $hdr);
    $res = $r->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '1']);
    $v = $byUid($res)[1]['list_unsubscribe'];
    T::lacks($token, $res->body());
    T::has('REDACTED-LINK(u.example)', $v);
    T::has('<mailto:u@example.com>', $v);
    T::same(true, $res->data['content']['messages'][0]['meta']['redaction']['applied']);
    T::lacks($token, $r->disk(), 'nothing sensitive reaches the cache');
    $raw = $r->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '1', 'reveal' => '1']);
    T::has($token, $byUid($raw)[1]['list_unsubscribe']);
    // without the scope, reveal is an error, never silently redacted text
    $plain = new Rig([], ['list'], ['one'], true);
    T::same(403, $plain->get('/v1/messages', ['account' => 'one', 'include_unsubscribe' => '1', 'reveal' => '1'])->status);
});

T::test('unsubscribe: an unredacted mailbox keeps the value as sent (cleaned)', static function () use ($withHeaders, $list, $byUid): void {
    $r = new Rig();      // account one: redact false
    $r->box->messages[1] = $withHeaders(1, "List-Unsubscribe: <https://u.example/unsubscribe?token=abcdef0123456789abcdef0123>\r\n");
    T::same('<https://u.example/unsubscribe?token=abcdef0123456789abcdef0123>', $byUid($list($r))[1]['list_unsubscribe']);
});

T::test('unsubscribe: size is bounded and the value is cleaned', static function () use ($withHeaders, $list, $byUid): void {
    $r = new Rig();
    $long = 'https://u.example/' . str_repeat('a', 100000);
    // Post comes first so it lies inside the 64 KB window; the 100 KB List-Unsubscribe is cut by it
    $r->box->messages[1] = $withHeaders(1, 'List-Unsubscribe-Post: ' . str_repeat('P', 5000) . "\r\nList-Unsubscribe: <$long>\r\n");
    $r->box->messages[3] = $withHeaders(3, 'List-Unsubscribe: <https://u.example/' . str_repeat('b', 50000) . ">\r\n");
    $r->box->messages[2] = $withHeaders(2, "List-Unsubscribe: <https://u.example/\u{200B}a\u{202E}b>, <java\tscript:x>, <mailto:ok@example.com>\r\n");
    $c = $byUid($list($r));
    T::true(strlen($c[1]['list_unsubscribe'] ?? '') <= 1000);
    T::true(strlen($c[1]['list_unsubscribe_post'] ?? '') > 0 && strlen($c[1]['list_unsubscribe_post']) <= 1000);
    T::true(strlen($c[1]['list_unsubscribe'] ?? '') > 0, 'a value cut by the window is still returned, bounded');
    T::true(strlen($c[3]['list_unsubscribe'] ?? '') > 0 && strlen($c[3]['list_unsubscribe']) <= 1000);
    T::same('<https://u.example/ab>, <unsupported-link-removed>, <mailto:ok@example.com>', $c[2]['list_unsubscribe'],
        'invisible characters removed; only http, https and mailto targets are kept');
    // a header block far larger than anything real is only read up to a fixed size
    $r2 = new Rig();
    $r2->box->messages[1] = $withHeaders(1, 'X-Pad: ' . str_repeat('x', 200000) . "\r\nList-Unsubscribe: <https://late.example/>\r\n");
    T::same(null, $byUid($list($r2))[1]['list_unsubscribe']);
});
