<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Just enough CSS to find hidden text. It applies inline styles and simple <style> selectors
 * (tag, .class, #id, tag.class, tag#id, *). It is not a browser, so the rule is: whatever may
 * hide text and cannot be evaluated sets $unresolved, and the API reports that.
 *
 * Work is bounded: only relevant properties are kept, and sheet size, rule count and classes
 * per element are capped. Going over a cap also sets $unresolved.
 */
final class Css
{
    public const VISIBLE = 0;
    public const UNSURE = 1;
    public const HIDDEN = 2;
    private const UNKNOWN = '?';

    private const MAX_CSS = 200000;
    private const MAX_RULES = 20000;
    private const MAX_CLASSES = 20;
    private const MAX_VALUE = 600;          // longer values are not evaluated
    private const IMPORTANT = 1000000000000;
    private const SPECIFICITY = 10000000;

    public bool $unresolved = false;

    /** @var array<string,array<string,array{0:string,1:int}>> selector => property => [value, weight] */
    private array $rules = [];
    /** @var array<string,string> lower-case selector => selector as written */
    private array $spelling = [];
    private int $cssBytes = 0;
    private int $ruleCount = 0;

    private const NUM = '[+-]?(?:\d*\.)?\d+(?:e[+-]?\d+)?';
    private const UNITS = 'px|pt|pc|em|rem|ex|ch|in|cm|mm|q|vw|vh|vmin|vmax|%';
    private const GLOBALS = ['inherit', 'initial', 'unset', 'revert', 'revert-layer'];
    private const DISPLAY = '/^(none|block|inline|inline-block|list-item|contents|flow-root|run-in|ruby|(inline-)?(table|flex|grid)'
        . '|table-(row|cell|column|caption|row-group|header-group|footer-group|column-group)|-webkit-(inline-)?(box|flex)'
        . '|(block|inline) (flow|flow-root|table|flex|grid|ruby))$/D';

    private const COLORS = ['color', 'text-fill-color', 'background-color'];
    private const LENGTHS = ['font-size', 'height', 'max-height', 'width', 'max-width', 'left', 'right', 'top', 'bottom',
        'margin-left', 'margin-top', 'padding-left', 'text-indent', 'line-height', 'letter-spacing'];
    private const OTHER = ['display', 'visibility', 'opacity', 'overflow', 'position', 'content-visibility', 'clip', 'clip-path',
        'transform', 'translate', 'scale', 'zoom', 'filter', 'mask', 'mask-image', 'mix-blend-mode', 'animation', 'animation-name',
        'line-clamp', 'text-security', 'background-image', 'white-space'];
    private const ALIASES = ['block-size' => 'height', 'max-block-size' => 'max-height', 'inline-size' => 'width',
        'max-inline-size' => 'max-width', 'inset-inline-start' => 'left', 'inset-inline-end' => 'right', 'inset-block-start' => 'top',
        'inset-block-end' => 'bottom', 'margin-inline-start' => 'margin-left', 'margin-block-start' => 'margin-top',
        'padding-inline-start' => 'padding-left', 'overflow-x' => 'overflow', 'overflow-y' => 'overflow'];

    private const NAMES = 'aliceblue:f0f8ff antiquewhite:faebd7 aqua:00ffff aquamarine:7fffd4 azure:f0ffff beige:f5f5dc bisque:ffe4c4 '
        . 'black:000000 blanchedalmond:ffebcd blue:0000ff blueviolet:8a2be2 brown:a52a2a burlywood:deb887 cadetblue:5f9ea0 '
        . 'chartreuse:7fff00 chocolate:d2691e coral:ff7f50 cornflowerblue:6495ed cornsilk:fff8dc crimson:dc143c cyan:00ffff '
        . 'darkblue:00008b darkcyan:008b8b darkgoldenrod:b8860b darkgray:a9a9a9 darkgreen:006400 darkgrey:a9a9a9 darkkhaki:bdb76b '
        . 'darkmagenta:8b008b darkolivegreen:556b2f darkorange:ff8c00 darkorchid:9932cc darkred:8b0000 darksalmon:e9967a '
        . 'darkseagreen:8fbc8f darkslateblue:483d8b darkslategray:2f4f4f darkslategrey:2f4f4f darkturquoise:00ced1 darkviolet:9400d3 '
        . 'deeppink:ff1493 deepskyblue:00bfff dimgray:696969 dimgrey:696969 dodgerblue:1e90ff firebrick:b22222 floralwhite:fffaf0 '
        . 'forestgreen:228b22 fuchsia:ff00ff gainsboro:dcdcdc ghostwhite:f8f8ff gold:ffd700 goldenrod:daa520 gray:808080 green:008000 '
        . 'greenyellow:adff2f grey:808080 honeydew:f0fff0 hotpink:ff69b4 indianred:cd5c5c indigo:4b0082 ivory:fffff0 khaki:f0e68c '
        . 'lavender:e6e6fa lavenderblush:fff0f5 lawngreen:7cfc00 lemonchiffon:fffacd lightblue:add8e6 lightcoral:f08080 lightcyan:e0ffff '
        . 'lightgoldenrodyellow:fafad2 lightgray:d3d3d3 lightgreen:90ee90 lightgrey:d3d3d3 lightpink:ffb6c1 lightsalmon:ffa07a '
        . 'lightseagreen:20b2aa lightskyblue:87cefa lightslategray:778899 lightslategrey:778899 lightsteelblue:b0c4de lightyellow:ffffe0 '
        . 'lime:00ff00 limegreen:32cd32 linen:faf0e6 magenta:ff00ff maroon:800000 mediumaquamarine:66cdaa mediumblue:0000cd '
        . 'mediumorchid:ba55d3 mediumpurple:9370db mediumseagreen:3cb371 mediumslateblue:7b68ee mediumspringgreen:00fa9a '
        . 'mediumturquoise:48d1cc mediumvioletred:c71585 midnightblue:191970 mintcream:f5fffa mistyrose:ffe4e1 moccasin:ffe4b5 '
        . 'navajowhite:ffdead navy:000080 oldlace:fdf5e6 olive:808000 olivedrab:6b8e23 orange:ffa500 orangered:ff4500 orchid:da70d6 '
        . 'palegoldenrod:eee8aa palegreen:98fb98 paleturquoise:afeeee palevioletred:db7093 papayawhip:ffefd5 peachpuff:ffdab9 peru:cd853f '
        . 'pink:ffc0cb plum:dda0dd powderblue:b0e0e6 purple:800080 rebeccapurple:663399 red:ff0000 rosybrown:bc8f8f royalblue:4169e1 '
        . 'saddlebrown:8b4513 salmon:fa8072 sandybrown:f4a460 seagreen:2e8b57 seashell:fff5ee sienna:a0522d silver:c0c0c0 skyblue:87ceeb '
        . 'slateblue:6a5acd slategray:708090 slategrey:708090 snow:fffafa springgreen:00ff7f steelblue:4682b4 tan:d2b48c teal:008080 '
        . 'thistle:d8bfd8 tomato:ff6347 turquoise:40e0d0 violet:ee82ee wheat:f5deb3 white:ffffff whitesmoke:f5f5f5 yellow:ffff00 '
        . 'yellowgreen:9acd32';

    // ---- reading declarations ----------------------------------------------------------

    /** Blank out strings and turn comments into a space, as a browser's tokenizer does. */
    private function strip(string $css): string
    {
        return (string) preg_replace_callback('~(["\'])(?:(?!\1)[^\\\\\n]|\\\\.)*+(\1)?|/\*.*?(?:\*/|$)~s', function (array $m): string {
            if ($m[0][0] === '/') {
                return ' ';
            }
            $this->unresolved = $this->unresolved || !isset($m[2]);     // a string without end
            return '""';
        }, $css);
    }

    /**
     * Relevant declarations of one block. Invalid values are ignored, so "display:none;display:bogus"
     * stays hidden.
     * @param string $css comments and strings already stripped
     * @return array<string,array{0:string,1:int}>
     */
    private function declarations(string $css, int $weight): array
    {
        if (trim($css) === '') {
            return [];
        }
        // Escapes may spell letters (d\isplay) but never act as punctuation.
        $css = (string) preg_replace_callback('/\\\\(?:([0-9a-fA-F]{1,6})\s?|(.))/s', static function (array $m): string {
            $c = ($m[1] ?? '') !== '' ? (hexdec($m[1]) < 127 ? chr((int) hexdec($m[1])) : '_') : ($m[2] ?? '_');
            return preg_match('/^[A-Za-z0-9-]$/D', $c) === 1 ? $c : '_';
        }, $css);
        if (strpbrk($css, "'{") !== false || str_contains(str_replace('""', '', $css), '"')) {
            $this->unresolved = true;               // nested rules or a broken string
        }
        $out = [];
        foreach (self::split(strtolower($css)) as $d) {
            $p = explode(':', $d, 2);
            if (count($p) !== 2) {
                continue;
            }
            $value = trim((string) preg_replace('/\s+/', ' ', $p[1]));
            $important = preg_match('/^(.*?)\s*! ?important$/D', $value, $m) === 1;
            $value = $important ? $m[1] : $value;
            if (strlen($value) > self::MAX_VALUE) {
                $value = self::UNKNOWN;
            }
            $w = $weight + ($important ? self::IMPORTANT : 0);
            foreach (self::expand((string) preg_replace('/^-webkit-/', '', trim($p[0])), $value) as $k => $v) {
                $v = self::accept($k, $v);
                if ($v === null) {
                    continue;
                }
                if (isset($out[$k]) && $k === 'font-size' && preg_match('/^[1-9][\d.]*$/D', $v) === 1) {
                    $this->unresolved = true;       // "font-size:0;font-size:12" depends on the document mode
                }
                if (!isset($out[$k]) || $w >= $out[$k][1]) {
                    $out[$k] = [$v, $w];
                }
            }
        }
        return $out;
    }

    /** Split at semicolons outside brackets. @return string[] */
    private static function split(string $css): array
    {
        if (strpbrk($css, '([{') === false) {
            return explode(';', $css);
        }
        $out = [];
        $depth = 0;
        $start = 0;
        preg_match_all('/[;()\[\]{}]/', $css, $m, PREG_OFFSET_CAPTURE);
        foreach ($m[0] as [$c, $at]) {
            if ($c === ';') {
                if ($depth === 0) {
                    $out[] = substr($css, $start, $at - $start);
                    $start = $at + 1;
                }
            } else {
                $depth = max(0, $depth + (str_contains('([{', $c) ? 1 : -1));
            }
        }
        $out[] = substr($css, $start);
        return $out;
    }

    /** Break up shorthands and drop properties that cannot hide text. @return array<string,string> */
    private static function expand(string $prop, string $v): array
    {
        $prop = self::ALIASES[$prop] ?? $prop;
        if (in_array($prop, self::COLORS, true) || in_array($prop, self::LENGTHS, true) || in_array($prop, self::OTHER, true)) {
            return [$prop => $v];
        }
        if ($v === self::UNKNOWN) {
            return match ($prop) {
                'background' => ['background-color' => $v, 'background-image' => 'url()'],
                'font' => ['font-size' => $v],
                'margin' => ['margin-top' => $v, 'margin-left' => $v],
                'padding' => ['padding-left' => $v],
                'inset' => ['top' => $v, 'left' => $v, 'right' => $v, 'bottom' => $v],
                default => [],
            };
        }
        if ($prop === 'background') {
            $image = preg_match('/url\(|gradient|image\(|image-set/', $v) === 1;
            $color = self::UNKNOWN;
            if (!str_contains($v, 'var(')) {
                $plain = (string) preg_replace('/(?:url|[a-z-]*gradient|[a-z-]*image|image-set)(\((?:[^()]++|(?1))*+\))/', ' ', $v);
                $color = 'transparent';
                foreach (self::words($plain) as $w) {
                    if (self::color($w) !== null || preg_match('/^[a-z-]+\(/', $w) === 1 || $w === 'currentcolor') {
                        $color = $w;
                    } elseif (preg_match('~^(none|transparent|repeat(-[xy])?|no-repeat|space|round|scroll|fixed|local|left|right|top|bottom|center'
                        . '|cover|contain|auto|[a-z]+-box|text|inherit|initial|unset|revert|/|,|[\d.+-]+[a-z%]*[,/]?)+$~', $w) !== 1) {
                        return [];                  // invalid shorthand: ignored as a whole
                    }
                }
            }
            return ['background-color' => $color, 'background-image' => $image ? 'url()' : 'none'];
        }
        if ($prop === 'font') {
            if (preg_match('~(?:^|\s)(0|' . self::NUM . '(?:' . self::UNITS . '))(?=/|\s|$)~', $v, $m) === 1) {
                return ['font-size' => $m[1]];
            }
            return str_contains($v, '(') ? ['font-size' => self::UNKNOWN] : [];
        }
        if (in_array($prop, ['margin', 'padding', 'inset'], true)) {
            $w = self::words($v);
            $top = $w[0] ?? '';
            $left = $w[3] ?? $w[1] ?? $top;
            return match ($prop) {
                'margin' => ['margin-top' => $top, 'margin-left' => $left],
                'padding' => ['padding-left' => $left],
                default => ['top' => $top, 'left' => $left, 'right' => $w[1] ?? $top, 'bottom' => $w[2] ?? $top],
            };
        }
        return [];
    }

    /** Split at spaces outside brackets. @return string[] */
    private static function words(string $v): array
    {
        preg_match_all('/(?:[^\s()]++|(\((?:[^()]++|(?1))*+\)))+/', $v, $m);
        return $m[0];
    }

    /** The value if a browser would accept it, UNKNOWN if it needs a real CSS engine, null if invalid. */
    private static function accept(string $prop, string $v): ?string
    {
        if ($v === self::UNKNOWN || in_array($v, self::GLOBALS, true)) {
            return $v;
        }
        if (preg_match('/(?:var|env|attr)\(/', $v) === 1) {
            return self::UNKNOWN;
        }
        if (preg_match('/^calc\( ?(' . self::NUM . '(?:' . self::UNITS . ')?) ?\)$/D', $v, $m) === 1) {
            $v = $m[1];
        }
        $function = str_contains($v, '(');
        if (in_array($prop, self::COLORS, true)) {
            return match (true) {
                $v === 'currentcolor', self::color($v) !== null => $v,
                $function => self::UNKNOWN,
                default => null,
            };
        }
        if (in_array($prop, self::LENGTHS, true)) {
            return match (true) {
                preg_match('/^' . self::NUM . '(?:' . self::UNITS . ')?$/D', $v) === 1 => $v,
                preg_match('/^(auto|none|normal|medium|small|large|x-small|x-large|xx-small|xx-large|xxx-large|smaller|larger|(min|max|fit)-content)$/D', $v) === 1 => $v,
                $function, preg_match('/^' . self::NUM . '[a-z]+$/D', $v) === 1 => self::UNKNOWN,
                default => null,
            };
        }
        $valid = match ($prop) {
            'display' => self::DISPLAY,
            'visibility' => '/^(visible|hidden|collapse)$/D',
            'overflow' => '/^(visible|hidden|clip|scroll|auto|overlay)( (visible|hidden|clip|scroll|auto))?$/D',
            'position' => '/^(static|relative|absolute|fixed|(-webkit-)?sticky)$/D',
            'content-visibility' => '/^(visible|auto|hidden)$/D',
            'opacity', 'zoom', 'scale' => '/^(normal|none|' . self::NUM . '%?)( ' . self::NUM . '%?)*$/D',
            default => null,
        };
        if ($valid === null || preg_match($valid, $v) === 1) {
            return $v;
        }
        return $function ? self::UNKNOWN : null;
    }

    // ---- style sheets ------------------------------------------------------------------

    public function addSheet(string $css): void
    {
        $this->cssBytes += strlen($css);
        if ($this->cssBytes > self::MAX_CSS) {
            $this->unresolved = true;
            return;
        }
        $this->parse(str_replace(['<!--', '-->'], ' ', $this->strip($css)), false, 0);
    }

    /** Braces are matched here; the work is bounded by MAX_CSS and the nesting limit. */
    private function parse(string $css, bool $conditional, int $depth): void
    {
        $pos = 0;
        $len = strlen($css);
        while ($pos < $len && ($open = strpos($css, '{', $pos)) !== false) {
            $prelude = substr($css, $pos, $open - $pos);
            $semi = strrpos($prelude, ';');         // skip "@import ...;" before a rule
            $prelude = trim($semi === false ? $prelude : substr($prelude, $semi + 1));
            $level = 1;
            $i = $open + 1;
            while ($i < $len && $level > 0) {
                $i += strcspn($css, '{}', $i);
                if ($i < $len) {
                    $level += $css[$i] === '{' ? 1 : -1;
                    $i++;
                }
            }
            $inner = substr($css, $open + 1, max(0, $i - $open - 1 - ($level === 0 ? 1 : 0)));
            $pos = $i;
            if ($prelude === '' || $prelude[0] !== '@') {
                $this->rule($prelude, $inner, $conditional);
                continue;
            }
            $at = strtolower($prelude);
            if (preg_match('/^@(-webkit-|-moz-|-o-|-ms-)?(font-face|keyframes|page|viewport|counter-style|property|font-feature-values|font-palette-values)\b/', $at) === 1
                || preg_match('/^@media\s+(only\s+)?print$/D', $at) === 1) {
                continue;                           // cannot hide text on screen (animations are flagged where used)
            }
            if ($depth >= 5) {
                $this->unresolved = true;
                return;
            }
            // Only "@media screen" and "@media all" certainly apply. Any other group is conditional.
            $plain = preg_match('/^@media\s+(only\s+)?(screen|all)$/D', $at) === 1;
            $this->parse($inner, $conditional || !$plain, $depth + 1);
        }
    }

    private function rule(string $selectors, string $body, bool $conditional): void
    {
        // Parse and judge the body once, not once per selector: that would be quadratic.
        $decl = $this->declarations($body, 0);
        $mayHide = null;
        foreach (explode(',', $selectors) as $sel) {
            if (++$this->ruleCount > self::MAX_RULES) {
                $this->unresolved = true;
                return;
            }
            $sel = trim($sel);
            if (!$conditional && preg_match('/^(\*|[A-Za-z][A-Za-z0-9]*)?([.#][A-Za-z0-9_-]+)?$/D', $sel, $m) === 1 && $sel !== '') {
                $tag = strtolower($m[1] ?? '');
                $tag = $tag === '*' ? '' : $tag;
                $key = $tag . ($m[2] ?? '');
                $lower = strtolower($key);
                if (($this->spelling[$lower] ??= $key) !== $key) {
                    $this->unresolved = true;       // .A and .a are the same or not, depending on the document mode
                }
                $specificity = ($tag === '' ? 0 : 1) + (isset($m[2]) ? ($m[2][0] === '#' ? 100 : 10) : 0);
                $weight = $specificity * self::SPECIFICITY + $this->ruleCount;
                $this->rules[$key] = self::merge($this->rules[$key] ?? [],
                    array_map(static fn (array $d): array => [$d[0], $d[1] + $weight], $decl));
                continue;
            }
            // Hover and similar states, and generated content, do not hide the mail's own text.
            $state = preg_match('/:(hover|active|focus|focus-within|focus-visible|visited)\b|::|:(before|after|first-line|first-letter)\b/i', $sel) === 1;
            if ($state && !str_contains($sel, '(')) {
                continue;
            }
            $mayHide ??= $this->mayHide(self::values($decl));
            if ($mayHide) {
                $this->unresolved = true;
            }
        }
    }

    private static function merge(array $base, array $add): array
    {
        foreach ($add as $k => $v) {
            if (!isset($base[$k]) || $v[1] >= $base[$k][1]) {
                $base[$k] = $v;
            }
        }
        return $base;
    }

    /** Could a rule that cannot be matched to elements hide text? Suspicious is enough. */
    private function mayHide(array $v): bool
    {
        if (self::assess($v, 16.0) !== self::VISIBLE || in_array($v['visibility'] ?? '', ['hidden', 'collapse'], true)) {
            return true;
        }
        if (isset($v['font-size']) && (self::px($v['font-size'], 16.0, 16.0) ?? 16.0) < HtmlToText::MIN_FONT_PX) {
            return true;
        }
        if (isset($v['opacity']) && self::number($v['opacity']) < 0.5) {
            return true;
        }
        $fg = self::color($v['text-fill-color'] ?? $v['color'] ?? '');
        $bg = self::color($v['background-color'] ?? '');
        if ($fg !== null) {
            return $fg[3] < 0.3 || (self::contrast($fg, $bg !== null && $bg[3] > 0 ? $bg : [255, 255, 255]) < 1.5);
        }
        return $bg !== null && $bg[3] > 0.5 && self::contrast($bg, [0, 0, 0]) < 1.5;
    }

    /** @return array<string,string> computed declarations for one element, inline style included */
    public function forElement(\DOMElement $el): array
    {
        $tag = strtolower($el->nodeName);
        $decl = [];
        if ($this->rules !== []) {
            $keys = ['', $tag];
            $classes = preg_split('/\s+/', $el->getAttribute('class'), self::MAX_CLASSES + 1, PREG_SPLIT_NO_EMPTY) ?: [];
            if (count($classes) > self::MAX_CLASSES) {
                $this->unresolved = true;
                array_pop($classes);
            }
            foreach ($classes as $c) {
                array_push($keys, ".$c", "$tag.$c");
            }
            $id = $el->getAttribute('id');
            if ($id !== '') {
                array_push($keys, "#$id", "$tag#$id");
            }
            foreach ($keys as $k) {
                if (isset($this->rules[$k])) {
                    $decl = self::merge($decl, $this->rules[$k]);
                } elseif (isset($this->spelling[strtolower($k)])) {
                    $this->unresolved = true;
                }
            }
        }
        if ($el->hasAttribute('style')) {
            $decl = self::merge($decl, $this->declarations($this->strip($el->getAttribute('style')), 1000 * self::SPECIFICITY));
        }
        return self::values($decl);
    }

    /** @return array<string,string> */
    private static function values(array $decl): array
    {
        return array_map(static fn (array $v): string => $v[0], $decl);
    }

    // ---- judging -----------------------------------------------------------------------

    /**
     * Does this element hide itself and everything in it, whatever its children say?
     * Inherited properties (colour, font size, visibility) are judged per text in HtmlToText.
     */
    public static function assess(array $v, float $em): int
    {
        $get = static fn (string $k): string => $v[$k] ?? '';
        $len = static fn (string $k): ?float => isset($v[$k]) ? self::px($v[$k], $em, 1000.0) : null;

        if ($get('display') === 'none' || $get('content-visibility') === 'hidden') {
            return self::HIDDEN;
        }
        foreach (['zoom', 'scale'] as $k) {
            if (is_numeric(rtrim(explode(' ', $get($k))[0], '%')) && self::number(explode(' ', $get($k))[0]) <= 0.2) {
                return self::HIDDEN;
            }
        }
        $unsure = false;
        foreach ($v as $k => $x) {
            // Computed box sizes are common and matter only together with hidden overflow.
            if ($x === self::UNKNOWN && !in_array($k, ['height', 'max-height', 'width', 'max-width', 'line-height', 'white-space', 'background-image'], true)) {
                $unsure = true;
            }
        }
        if (preg_match('/hidden|clip/', $get('overflow')) === 1) {
            foreach (['height', 'max-height', 'width', 'max-width'] as $k) {
                $n = $len($k);
                if ($n !== null && $n <= 4) {
                    return self::HIDDEN;
                }
                $unsure = $unsure || $get($k) === self::UNKNOWN || ($n !== null && $n < 10);
            }
            if (($len('text-indent') ?? 0) >= 900 || ($len('padding-left') ?? 0) >= 900) {
                return self::HIDDEN;
            }
            $unsure = $unsure || ($len('line-height') ?? 16) < 4;
        }
        $offset = ['margin-left', 'padding-left', 'text-indent'];
        if (preg_match('/absolute|fixed|relative|sticky/', $get('position')) === 1) {
            array_push($offset, 'left', 'right');
            foreach (['top', 'bottom'] as $k) {
                if (($len($k) ?? 0) <= -300) {
                    return self::HIDDEN;
                }
                $unsure = $unsure || ($len($k) ?? 0) >= 1500;
            }
        }
        foreach ($offset as $k) {
            $n = $len($k) ?? 0;
            if ($n <= -300 || $n >= 1500) {
                return self::HIDDEN;
            }
            $unsure = $unsure || $n >= 900;
        }
        if (($len('margin-top') ?? 0) <= -300) {
            return self::HIDDEN;
        }
        if (preg_match('/^rect\(\s*([01](px)?[\s,]*){4}\)$/', $get('clip')) === 1
            || preg_match('/inset\(\s*(100|[5-9]\d)%|(circle|ellipse)\(\s*0/', $get('clip-path')) === 1
            || preg_match('/scale(3d|x|y)?\(\s*-?0*(\.[01]\d*)?\s*[,)]|translate(3d|x|y)?\([^)]*-?\d{4,}/', $get('transform')) === 1
            || preg_match('/-?\d{4,}/', $get('translate')) === 1
            || preg_match('/opacity\(\s*0*(\.0\d*)?%?\s*\)/', (string) preg_replace('/alpha\([^)]*\)/', '', $get('filter'))) === 1) {
            return self::HIDDEN;
        }
        $harmless = [
            'clip' => '/^auto$/', 'clip-path' => '/^none$/', 'mask' => '/^none$/', 'mask-image' => '/^none$/',
            'mix-blend-mode' => '/^normal$/', 'animation' => '/^none$/', 'animation-name' => '/^none$/', 'line-clamp' => '/^none$/',
            'text-security' => '/^none$/', 'filter' => '/^(none|alpha\(.*\)|progid:.*)$/',
            'transform' => '/^(none|((translate|rotate)(x|y|z|3d)?\([^()]*\)|scale(x|y)?\(\s*[1-9.][^()]*\)|\s)+)$/',
        ];
        foreach ($harmless as $k => $re) {
            $unsure = $unsure || (isset($v[$k]) && !in_array($v[$k], self::GLOBALS, true) && preg_match($re, $v[$k]) !== 1);
        }
        return $unsure || ($len('letter-spacing') ?? 0) <= -3 ? self::UNSURE : self::VISIBLE;
    }

    /** Opacity and the like as a number; 1 when not given as a number. */
    public static function number(string $v): float
    {
        $n = rtrim($v, '%');
        return is_numeric($n) ? (float) $n / ($n !== $v ? 100 : 1) : 1.0;
    }

    /** Length in px, or null when it is not a length. */
    public static function px(string $v, float $em, float $hundredPercent): ?float
    {
        if (preg_match('/^(' . self::NUM . ')(' . self::UNITS . ')?$/D', $v, $m) !== 1) {
            return null;
        }
        $n = (float) $m[1];
        return $n * match ($m[2] ?? '') {
            '', 'px' => 1,
            'pt' => 4 / 3,
            'pc', 'rem' => 16,
            'em' => $em,
            'ex', 'ch' => $em / 2,
            '%' => $hundredPercent / 100,
            'in' => 96,
            'cm' => 37.8,
            'mm' => 3.78,
            'q' => 0.945,
            default => 6,           // viewport units, on a small screen
        };
    }

    /** @return array{0:int,1:int,2:int,3:float}|null red, green, blue, alpha; null when not understood */
    public static function color(string $v): ?array
    {
        static $names = null;
        if ($names === null) {
            $names = [];
            foreach (explode(' ', self::NAMES) as $pair) {
                [$n, $hex] = explode(':', $pair);
                $names[$n] = $hex;
            }
        }
        $v = strtolower(trim($v));
        if ($v === 'transparent') {
            return [0, 0, 0, 0.0];
        }
        if (preg_match('/^#?([0-9a-f]{3,4}|[0-9a-f]{6}|[0-9a-f]{8})$/D', $names[$v] ?? $v, $m) === 1) {
            $h = strlen($m[1]) < 6 ? (string) preg_replace('/(.)/', '$1$1', $m[1]) : $m[1];
            return [(int) hexdec(substr($h, 0, 2)), (int) hexdec(substr($h, 2, 2)), (int) hexdec(substr($h, 4, 2)),
                strlen($h) === 8 ? hexdec(substr($h, 6, 2)) / 255 : 1.0];
        }
        if (preg_match('~^(rgb|hsl)a?\(([^()]*)\)$~D', $v, $m) !== 1) {
            return null;
        }
        $p = preg_split('~[\s,/]+~', trim($m[2])) ?: [];
        if (count($p) < 3 || count($p) > 4 || preg_match('/^(' . self::NUM . '(%|deg)? ?)+$/D', implode(' ', $p)) !== 1) {
            return null;
        }
        $alpha = isset($p[3]) ? self::number($p[3]) : 1.0;
        if ($m[1] === 'rgb') {
            $c = array_map(static fn (string $x): int => (int) max(0, min(255, (float) $x * (str_ends_with($x, '%') ? 2.55 : 1))), array_slice($p, 0, 3));
            return [$c[0], $c[1], $c[2], $alpha];
        }
        [$h, $s, $l] = [fmod(fmod((float) $p[0], 360) + 360, 360) / 30, max(0, min(1, (float) $p[1] / 100)), max(0, min(1, (float) $p[2] / 100))];
        $f = static function (int $n) use ($h, $s, $l): int {
            $k = fmod($n + $h, 12);
            return (int) round(255 * ($l - $s * min($l, 1 - $l) * max(-1, min($k - 3, 9 - $k, 1))));
        };
        return [$f(0), $f(8), $f(4), $alpha];
    }

    /** WCAG contrast ratio: 1 (same) to 21 (black on white). */
    public static function contrast(array $a, array $b): float
    {
        $lum = static function (array $c): float {
            $f = static fn (float $x): float => $x <= 0.03928 ? $x / 12.92 : (($x + 0.055) / 1.055) ** 2.4;
            return 0.2126 * $f($c[0] / 255) + 0.7152 * $f($c[1] / 255) + 0.0722 * $f($c[2] / 255);
        };
        [$x, $y] = [$lum($a) + 0.05, $lum($b) + 0.05];
        return max($x, $y) / min($x, $y);
    }
}
