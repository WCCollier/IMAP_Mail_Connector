<?php
declare(strict_types=1);

use MailApi\Cache;
use MailApi\Input;

$in = static fn (array $p): Input => new Input($p, array_map('strval', array_keys($p)));
$bad = static fn (callable $f, string $note = '') => T::error(400, 'invalid_parameter', $f, $note);

T::test('account ids', static function () use ($in, $bad): void {
    T::same('main-1.x_y', $in(['account' => 'main-1.x_y'])->account());
    foreach (['', '../x', 'a..b', 'A', 'a/b', "a\n", "a\0", str_repeat('a', 64), '.a'] as $v) {
        $bad(static fn () => $in(['account' => $v])->account(), $v);
    }
    T::same(['a', 'b'], $in(['accounts' => 'a,b,a'])->accounts());
    $bad(static fn () => $in(['accounts' => 'a,,b'])->accounts());
});

T::test('folder names', static function () use ($in, $bad): void {
    foreach (['INBOX', 'INBOX.Sent Items', 'Work/2026', 'INBOX.Büro', 'A&B', "O'Brien"] as $v) {
        T::same($v, $in(['folder' => $v])->folder());
    }
    T::same('INBOX', $in([])->folder());
    foreach (['{evil.example:143}INBOX', 'a}b', 'a"b', "a\r\nb", 'a\\b', '*', 'IN%', '../x', 'a/../b', '/etc/passwd', '~root', '#news.x',
        'a//b', 'x/', 'x.', ' x', "\xff", str_repeat('a', 256), 'INBOX..x'] as $v) {
        $bad(static fn () => $in(['folder' => $v])->folder(), $v);
    }
});

T::test('UIDs', static function () use ($in, $bad): void {
    T::same([5, 7], $in(['uid' => '5,7,5'])->uids(10));
    T::same([5], $in(['uid' => 5])->uids(10));
    T::same(4294967295, $in(['uid' => '4294967295'])->uint32('uid', true));
    foreach (['0', '-1', '1:*', '*', '1,', '1 2', '01', '4294967296', '1e3', "1\n", '1,2,3'] as $v) {
        $bad(static fn () => $in(['uid' => $v])->uids(2), $v);
        $bad(static fn () => $in(['uid' => $v])->uint32('uid', true), $v);
    }
    $bad(static fn () => $in([])->uint32('uid', true));
});

T::test('dates, booleans, limits and parts', static function () use ($in, $bad): void {
    T::same('2026-12-16', $in(['since' => '2026-12-16'])->date('since'));
    foreach (['2026-02-30', '16-Dec-2026', '2026-1-1', '2026-12-16" ALL', 'yesterday', "2026-12-16\n"] as $v) {
        $bad(static fn () => $in(['since' => $v])->date('since'), $v);
    }
    T::same([true, false, true, null], [$in(['u' => '1'])->bool('u'), $in(['u' => 'false'])->bool('u'), $in(['u' => true])->bool('u'), $in([])->bool('u')]);
    T::same(false, $in(['u' => false])->bool('u'));
    $bad(static fn () => $in(['u' => 'yes'])->bool('u'));
    T::same(25, $in([])->limit(25, 100));
    $bad(static fn () => $in(['limit' => '101'])->limit(25, 100));
    T::same('2.1.3', $in(['part' => '2.1.3'])->part());
    foreach (['0', '1.', '.1', '1.0', '../1', '1.MIME', 'HEADER', '1/2', "1\n"] as $v) {
        $bad(static fn () => $in(['part' => $v])->part(), $v);
    }
});

T::test('search criteria cannot be injected', static function () use ($bad): void {
    T::same('UNSEEN SINCE "16-Dec-2026" FROM "a@b.c" SUBJECT "x y" TEXT "z"', Input::criteria('2026-12-16', true, 'a@b.c', 'x y', 'z'));
    T::same('ALL', Input::criteria(null, false));
    T::same('SUBJECT "{5}"', Input::criteria(null, false, null, '{5}'));
    foreach (['x" DELETED TEXT "', "x\r\nA1 LOGOUT", "x\ny", 'back\\slash', "nul\0", "\xc3(", str_repeat('a', 201)] as $v) {
        $bad(static fn () => Input::criteria(null, false, $v), $v);
        $bad(static fn () => Input::criteria(null, false, null, $v), $v);
        $bad(static fn () => Input::criteria(null, false, null, null, $v), $v);
    }
});

T::test('unknown and mistyped parameters; values are never repeated', static function () use ($bad): void {
    $bad(static fn () => new Input(['x' => '1'], ['y']));
    $bad(static fn () => new Input(['y' => ['a']], ['y']));
    $e = $bad(static fn () => new Input(['subject' => 'topsecret'], ['account']));
    T::has('POST /v1/search', $e->getMessage());
    T::lacks('topsecret', $e->getMessage());
});

T::test('cache: hashed paths, expiry, forget and purge', static function (): void {
    $d = T::dir();
    $c = new Cache($d, 100);
    $now = time();
    $c->put('../../evil', ['../k'], ['v' => 1], $now);
    $files = glob("$d/*/*") ?: [];
    T::same(1, count($files));
    T::true(preg_match('~^/[a-f0-9]{64}/[a-f0-9]{64}\.json$~', substr($files[0], strlen($d))) === 1);
    T::same(0600, fileperms($files[0]) & 0777);
    T::same(['v' => 1], $c->get('../../evil', ['../k'], $now + 99)['data']);
    T::same(null, $c->get('../../evil', ['../k'], $now + 100));
    T::same(null, $c->get('other', ['../k'], $now));
    $c->sweep($now + 101);
    T::same([], glob("$d/*/*"));
    $c->put('a', ['k'], [], $now);
    $c->put('b', ['k'], [], $now);
    $c->forget('a');
    T::same([null, []], [$c->get('a', ['k'], $now), $c->get('b', ['k'], $now)['data']]);
});
