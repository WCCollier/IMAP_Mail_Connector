<?php
declare(strict_types=1);

/* H1, wider than the report: no text pattern may take quadratic time on hostile input. */

use MailApi\HtmlToText;
use MailApi\Links;
use MailApi\Redactor;
use MailApi\Text;
use MailApi\TooComplex;

$units = ['1234.', '1234-', '1234+', '1234,', '1234_', '1234 ', 'a-', 'a1', 'a1-', '1 ', 'a.', 'code', 'code ', 'code    ', 'code a', 'verif', 'auth',
    'your a b c ', 'your', 'reset ', 'enter ', 'password', 'http://', 'https://a.b/r ', '/help', ' ', "\n", "a-b-c\n", 'é1234 ', '(', ')', 'a:', ';',
    '\\"', "\\'", '\\', 'ABCD', 'AB12', '@', '/*'];

/** Run f on each case. Stop soon when something is slow, so that a failing run ends. @return string[] */
$slow = static function (iterable $cases, float $limit): array {
    $bad = [];
    foreach ($cases as $name => $f) {
        $t = microtime(true);
        $f();
        $t = microtime(true) - $t;
        if ($t > $limit) {
            $bad[] = sprintf('%s took %.1f s', $name, $t);
            if (count($bad) >= 6) {
                break;
            }
        }
    }
    return $bad;
};

T::test('redaction of hostile text is fast and loses nothing', static function () use ($units, $slow): void {
    $cases = static function (int $size) use ($units): Generator {
        foreach ($units as $u) {
            foreach (['', 'your verification code ', 'https://a.example/'] as $start) {
                yield "$start+" . json_encode($u) => static function () use ($start, $u, $size): void {
                    $s = $start . str_repeat($u, intdiv($size, strlen($u))) . ' END';
                    T::true(str_ends_with((new Redactor([$s]))->apply($s), 'END'), "$start " . json_encode($u) . ' ' . preg_last_error_msg());
                };
            }
        }
    };
    T::same([], $slow($cases(50000), 0.3));
    T::same([], $slow($cases(2000000), 2.0));
});

T::test('links, characters and HTML stay fast', static function () use ($units, $slow): void {
    $frames = ['<p>%s</p>', '<a href="https://%s">x</a>', '<a href="%s">x</a>', '<p style="%s">x</p>', '<p style=\'"%s\'>x</p>', '<p class="%s">x</p>',
        '<style>%s</style>x', '<style>"%s</style>x', '<style>.a{%s}</style>x', '<style>%s{color:red}</style>x'];
    foreach (['background', 'clip-path', 'clip', 'color', 'margin', 'transform', 'translate', 'filter', 'opacity', 'font', 'animation', 'left'] as $p) {
        $frames[] = "<p style=\"$p:%s\">x</p>";
    }
    array_push($units, 'url(', 'left', 'left ', 'x! ', '1px ', '1', 'translate(1) ', 'translate(1', 'alpha(', 'a( ', 'scale(', 'none ', 'margin:((((((((;', '.a{', '@media x{');
    $cases = static function (int $size) use ($units, $frames): Generator {
        foreach ($units as $u) {
            $s = str_repeat($u, intdiv($size, strlen($u)));
            foreach ($frames as $frame) {
                yield $frame . ' of ' . json_encode($u) => static function () use ($frame, $s): void {
                    try {
                        HtmlToText::convert(str_replace('%s', str_contains($frame, '<style>') ? $s : strtr($s, ['"' => '&quot;', "'" => '&#39;']), $frame));
                    } catch (TooComplex) {
                    }
                };
            }
            yield 'links of ' . json_encode($u) => static function () use ($s): void {
                Links::display(Links::normalize('https://' . $s));
                Links::inspect(substr($s, 0, 300), 'https://' . $s);
                Text::stripInvisible($s);
                Text::line($s, 300);
            };
        }
    };
    T::same([], $slow($cases(20000), 0.3));
    T::same([], $slow($cases(190000), 2.0));
});
