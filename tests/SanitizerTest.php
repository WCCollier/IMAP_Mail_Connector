<?php
declare(strict_types=1);

use MailApi\HtmlToText;
use MailApi\Mime;
use MailApi\Text;

$html = static fn (string $h): string => HtmlToText::convert($h)['text'];

T::test('basic structure, entities and whitespace', static function () use ($html): void {
    T::same("Hello & bye\n\nSecond line\nbroken\n\n- one\n- two", $html('<p>Hello   &amp; bye</p><p>Second line<br>broken</p><ul><li>one</li><li>two</li></ul>'));
    T::same('Grüße 日本', $html('<p>Grüße 日本</p>'));
    T::same('', $html(''));
    T::same('just text', $html('just text'));
});

T::test('a hostile meta charset cannot change decoding', static function () use ($html): void {
    T::same('é', $html('<html><head><meta charset="utf-7"></head><body>é</body></html>'));
});

T::test('scripts, styles, comments and embedded content are dropped', static function () use ($html): void {
    $t = $html('<title>EVIL1</title><style>.x{color:red} EVIL2</style><script>EVIL3</script><!-- EVIL4 --><!--[if mso]>EVIL5<![endif]-->'
        . '<template>EVIL6</template><svg><text>EVIL7</text></svg><iframe>EVIL8</iframe><p>ok</p>');
    T::same('ok', $t);
});

T::test('hidden elements are removed and counted', static function (): void {
    $hidden = [
        'display:none', 'DISPLAY : NONE !important', 'visibility:hidden', 'opacity:0', 'opacity:0.01', 'font-size:0', 'font-size:0px',
        'font-size:1px', 'font-size:0.01em', 'font-size:5%', 'font:0/0 a', 'max-height:0;overflow:hidden', 'height:0px;overflow:hidden',
        'width:1px;overflow:hidden', 'text-indent:-9999px', 'position:absolute;left:-9999px', 'position:fixed;top:-5000px',
        'clip:rect(0,0,0,0)', 'clip-path:inset(100%)', 'transform:scale(0)', 'color:#fff', 'color:white', 'color:#fefefe',
        'color:rgb(255,255,255)', 'color:rgba(0,0,0,0)', 'color:hsl(0,0%,100%)', 'color:transparent', 'background:#123456;color:#123457',
        'd\isplay:none', 'display/**/:none', 'disp\6c ay:none', 'filter:opacity(0)', 'content-visibility:hidden',
    ];
    foreach ($hidden as $css) {
        $r = HtmlToText::convert('<p>shown</p><div style="' . $css . '">SECRET</div>');
        T::same('shown', $r['text'], $css);
        T::same([1, 6], [$r['hidden_segments'], $r['hidden_chars']], $css);
    }
    T::same('shown', HtmlToText::convert('<p>shown</p><div hidden>SECRET</div>')['text']);
    T::same('shown', HtmlToText::convert('<p>shown</p><font color="#ffffff">SECRET</font>')['text']);
});

T::test('visible styling is kept', static function (): void {
    foreach (['color:#000', 'color:#777', 'background:#000;color:#fff', 'background-image:url(x.png);color:#fff', 'opacity:0.9',
        'font-size:12px', 'font:700 14px Arial', 'max-height:100px;overflow:hidden', 'width:100%;overflow:hidden', 'display:block', 'text-indent:10px'] as $css) {
        $r = HtmlToText::convert('<div style="' . $css . '">VISIBLE</div>');
        T::same('VISIBLE', $r['text'], $css);
        T::same(0, $r['hidden_segments'], $css);
    }
});

T::test('children can restore inherited size, colour and visibility', static function () use ($html): void {
    T::same('body', $html('<table><tr><td style="font-size:0px"><div style="font-size:14px">body</div></td></tr></table>'));
    T::same('back', $html('<div style="visibility:hidden">gone<span style="visibility:visible">back</span></div>'));
    T::same('light', $html('<table bgcolor="#222222"><tr><td><span style="color:#fff">light</span></td></tr></table>'));
    T::same('', $html('<div style="display:none"><span style="display:block">gone</span></div>'));
});

T::test('style sheet rules: simple selectors apply, others are flagged', static function (): void {
    $r = HtmlToText::convert('<style>.h{display:none} #i, b.z{font-size:0}</style><p class="a h">X1</p><p id="i">X2</p><b class="z">X3</b><p>ok</p>');
    T::same('ok', $r['text']);
    T::same(false, $r['unresolved_hiding_css']);
    $r = HtmlToText::convert('<style>@media screen { .h { display:none !important } }</style><p class="h" style="display:block">X</p>ok');
    T::same('ok', $r['text']);
    T::true(HtmlToText::convert('<style>div p.h{display:none}</style><div><p class="h">X</p></div>')['unresolved_hiding_css']);
    $r = HtmlToText::convert('<style>@media (max-width:600px){.m{display:none}}</style><p class="m">desktop</p>');
    T::same('desktop', $r['text']);
    T::true($r['unresolved_hiding_css']);
});

T::test('invisible and bidirectional characters are stripped', static function (): void {
    $s = "a\u{200B}b\u{200D}c\u{202E}d\u{FEFF}e\u{00AD}f\u{E0041}\u{E0042}g\u{2066}h\x1b[31mi\0j\u{FE0F}";
    [$t, $n] = Text::stripInvisible($s);
    T::same('abcdefgh[31mij', $t);
    T::same(11, $n);
    T::same('ignore me', HtmlToText::convert("ig\u{200B}nore&#8203; &#x202E;me")['text']);
    T::same(["x\ny\nz", 0], Text::stripInvisible("x\r\ny\u{2028}z"));
});

T::test('links show their target', static function (): void {
    $r = HtmlToText::convert('<a href="https://evil.example/a?b=1&amp;c=2">Click here</a>');
    T::same('Click here [https://evil.example/a?b=1&c=2]', $r['text']);
    T::same([['text' => 'Click here', 'url' => 'https://evil.example/a?b=1&c=2', 'host_mismatch' => false, 'warnings' => []]], $r['links']);
    T::same('https://a.example/', HtmlToText::convert('<a href="https://a.example/">https://a.example/</a>')['text']);
    T::true(HtmlToText::convert('<a href="https://evil.example/">www.mybank.com</a>')['links'][0]['host_mismatch']);
    T::true(HtmlToText::convert('<a href="https://mybank.com@evil.example/">mybank.com</a>')['links'][0]['host_mismatch']);
    T::same(false, HtmlToText::convert('<a href="https://login.mybank.com/x">mybank.com</a>')['links'][0]['host_mismatch']);
});

T::test('unsafe, relative and hidden links', static function () use ($html): void {
    T::same('x [unsafe javascript link removed]', $html('<a href="java&#10;script:alert(1)">x</a>'));
    T::same('x [unsafe data link removed]', $html('<a href="data:text/html,hi">x</a>'));
    T::same('x [relative link removed]', $html('<a href="/foo">x</a>'));
    T::same('', $html('<a href="https://hidden.example/" style="display:none">x</a>'));
    T::same('', $html('<a href="https://hidden.example/"></a>'));
    T::same('[image alt: Logo] [https://a.example/]', $html('<a href="https://a.example/"><img src="x" alt="Logo"></a>'));
    T::same('x [https://a.example/%5Dinjected%5B]', $html('<a href="https://a.example/]injected[">x</a>'));
});

T::test('malformed and deeply nested HTML does not crash', static function () use ($html): void {
    T::has('tail', $html('<div><p>unclosed <b>bold <i>x</p> tail'));
    $html(str_repeat('<div>', 5000) . 'deep');
    $html("<p>\xff\xfe broken utf8</p>");
    T::true(true);
});

T::test('headers: encoded words, folding and header injection', static function (): void {
    T::same('Grüße aus Köln', Text::header('=?UTF-8?Q?Gr=C3=BC=C3=9Fe_aus?= =?ISO-8859-1?Q?_K=F6ln?='));
    T::same('Hello', Text::header('=?utf-8?B?SGVsbG8=?='));
    T::same('a b', Text::header('=?utf-8?Q?a=0D=0Ab?='));
    T::same('ab', Text::header("=?utf-8?Q?a=E2=80=8Bb?="));
    T::same('abc', Text::header('=?bogus-charset?Q?abc?='));
    $h = Text::parseHeaders("Subject: one\r\n two\r\nX-A: 1\r\nX-A: 2\r\n\r\nBody: no\r\n");
    T::same(['subject' => ['one two'], 'x-a' => ['1', '2']], $h);
});

T::test('charset conversion', static function (): void {
    T::same('café', Text::utf8("caf\xe9", 'iso-8859-1'));
    T::same('“q”', Text::utf8("\x93q\x94", 'windows-1252'));
    T::same('日本', Text::utf8(mb_convert_encoding('日本', 'SJIS', 'UTF-8'), 'shift_jis'));
    T::same('café', Text::utf8('café', ''));
    T::true(preg_match('//u', Text::utf8("\xff\xfe\x80", 'no/such"charset')) === 1);
});

T::test('cut respects character boundaries', static function (): void {
    T::same('日本', Text::cut('日本語', 2));
    T::same('abc', Text::cut('abc', 3));
    T::true(preg_match('//u', Text::cut(str_repeat('é', 5000), 501)) === 1);
});

T::test('MIME section numbers, attachments and file names', static function (): void {
    $pdf = FakeMailbox::text('application', 'pdf', 'x', 'base64', ['dparams' => ['filename' => '../../etc/pass"wd.pdf'], 'disposition' => 'attachment']);
    $tree = FakeMailbox::multi('mixed', [
        FakeMailbox::multi('alternative', [FakeMailbox::text('text', 'plain', 'a'), FakeMailbox::text('text', 'html', 'b')]),
        $pdf,
        FakeMailbox::text('message', 'rfc822', 'fwd'),
    ]);
    $l = Mime::analyze($tree)['leaves'];
    T::same([false, false], [Mime::analyze($tree)['ambiguous'], Mime::analyze($tree)['truncated']]);
    T::same(['1.1', '1.2', '2', '3'], array_column($l, 'section'));
    T::same([false, false, true, true], array_column($l, 'is_attachment'));
    T::same('_.._etc_pass_wd.pdf', $l[2]['filename']);
    T::same('1', Mime::analyze(FakeMailbox::text('text', 'plain', 'x'))['leaves'][0]['section']);
    $star = FakeMailbox::text('application', 'pdf', 'x', 'none', ['dparams' => ['filename*' => "utf-8''r%C3%A9sum%C3%A9.pdf"]]);
    T::same('résumé.pdf', Mime::analyze($star)['leaves'][0]['filename']);
    $cont = FakeMailbox::text('application', 'pdf', 'x', 'none', ['dparams' => ['filename*0' => 'long', 'filename*1' => 'name.pdf']]);
    T::same('longname.pdf', Mime::analyze($cont)['leaves'][0]['filename']);
});
