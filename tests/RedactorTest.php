<?php
declare(strict_types=1);

use MailApi\Redactor;

$run = static function (string $body, string $subject = ''): array {
    $r = new Redactor([$subject, $body]);
    return [$r->apply($body), $r->codes, $r->links];
};

T::test('one-time codes are redacted', static function () use ($run): void {
    foreach (['Your verification code is 482913.', 'Use 482 913 as your one-time code', 'G-482913 is your Google verification code',
        'Security code: X7K2-99QP', 'Your login code: AB12CD', 'OTP 4829', 'Enter this code: 4 8 2 9 1 3'] as $s) {
        [$t, $codes] = $run($s);
        T::has('REDACTED-CODE', $t);
        T::true($codes >= 1, $s);
        T::true(preg_match('/\d{2}/', $t) === 0, $t);
    }
    T::has("\nREDACTED-CODE\n", $run("Hi\n482913\nThanks", 'Your sign-in code')[0]);
});

T::test('ordinary numbers are left alone', static function () use ($run): void {
    foreach (['Invoice 482913 is due on 2026-12-16 for $1,500.00.', 'Meeting room 1234 at 10:30', 'Order AB12CD shipped'] as $s) {
        T::same([$s, 0, 0], $run($s));
    }
});

T::test('reset and magic links are redacted; the host stays visible', static function () use ($run): void {
    [$t, , $links] = $run('Reset here: https://shop.example/account/reset?token=abcdef123456 now');
    T::same('Reset here: REDACTED-LINK(shop.example) now', $t);
    T::same(1, $links);
    T::same('REDACTED-LINK(click.example)', $run('https://click.example/ls/click?upn=Zm9vYmFyYmF6cXV4MTIzNDU2', 'Password reset request')[0]);
    T::same('REDACTED-LINK(a.example)', $run('https://a.example/magic/9f8e7d6c5b4a')[0]);
    T::lacks('tok', $run("Sign in link\nhttps://a.example/x?tok=1")[0]);
});

T::test('ordinary links are left alone', static function () use ($run): void {
    foreach (['See https://news.example/2026/12/story.html today', 'https://shop.example/products?id=12', 'https://a.example/login'] as $s) {
        T::same([$s, 0, 0], $run($s));
    }
});

T::test('placeholders survive many links and private-use characters', static function () use ($run): void {
    $s = '';
    for ($i = 0; $i < 25; $i++) {
        $s .= "https://n.example/$i ";
    }
    T::same($s, $run($s)[0]);
    T::same('b', $run("\u{E000}b\u{E000}")[0]);
});
