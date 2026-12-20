<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Convert an HTML mail body to the text a human would see. Scripts, styles, comments and
 * text hidden by CSS are dropped and counted. Link targets are written out after the label.
 * Anything that may hide text but cannot be evaluated is reported as unresolved_hiding_css.
 */
final class HtmlToText
{
    public const MIN_FONT_PX = 4.0;
    private const MAX_HTML = 524288;        // after removing data: URIs
    private const MAX_TAGS = 60000;
    private const MAX_ATTRIBUTES = 300;     // per tag; libxml needs quadratic time for many attributes
    private const MAX_SCAN = 10485760;      // bytes read while counting attributes
    private const MAX_LINKS = 200;

    private const DROP = ['script', 'style', 'title', 'meta', 'link', 'base', 'template', 'object', 'embed', 'iframe',
        'frame', 'frameset', 'noframes', 'noembed', 'applet', 'svg', 'math', 'audio', 'video', 'canvas', 'input', 'datalist', 'select', 'rp'];
    private const BLOCK = ['address', 'article', 'aside', 'blockquote', 'center', 'dd', 'details', 'div', 'dl', 'dt', 'fieldset',
        'figure', 'footer', 'form', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'header', 'li', 'main', 'nav', 'ol', 'p', 'pre',
        'section', 'summary', 'table', 'tr', 'ul'];

    private string $out = '';
    private Css $css;
    /** @var list<array{text:string,url:string,host_mismatch:bool,warnings:string[]}> */
    private array $links = [];
    private int $linkCount = 0;
    private int $hiddenSegments = 0;
    private int $hiddenChars = 0;
    private int $invisible = 0;
    private int $steps = 0;

    private function __construct(private readonly float $deadline)
    {
        $this->css = new Css();
    }

    /**
     * @param string $html valid UTF-8
     * @param float $seconds time allowed
     * @return array{text:string,links:array,links_total:int,hidden_segments:int,hidden_chars:int,invisible_chars:int,unresolved_hiding_css:bool,degraded:bool}
     * @throws TooComplex
     */
    public static function convert(string $html, float $seconds = 3.0): array
    {
        $self = new self(microtime(true) + $seconds);
        $degraded = !class_exists(\DOMDocument::class);
        $html = self::guard(str_replace("\0", '', $html));
        if ($degraded) {
            $html = (string) preg_replace('~<(script|style|title|template)\b.*?(</\1\s*>|$)|<!--.*?(-->|$)~is', ' ', $html);
            $html = (string) preg_replace('~<(br|/p|/div|/tr|/li|/h[1-6])\b[^>]*>~i', "\n", $html);
            $self->out = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        } else {
            $self->dom($html);
        }
        [$text, $n] = Text::stripInvisible($self->out);
        $text = (string) preg_replace('/[ \t\x{00A0}]+/u', ' ', $text);
        $text = (string) preg_replace(['/ ?\n ?/', '/\n{3,}/'], ["\n", "\n\n"], $text);
        return [
            'text' => trim($text),
            'links' => $self->links,
            'links_total' => $self->linkCount,
            'hidden_segments' => $self->hiddenSegments,
            'hidden_chars' => $self->hiddenChars,
            'invisible_chars' => $n + $self->invisible,
            'unresolved_hiding_css' => $self->css->unresolved,
            'degraded' => $degraded,
        ];
    }

    /**
     * Refuse input that could keep libxml busy for minutes. This must happen before parsing,
     * because PHP cannot interrupt the parser.
     */
    private static function guard(string $html): string
    {
        $html = (string) preg_replace('~data:[a-z0-9.+-]*/[^"\'\s>)]{100,}~i', 'data:,', $html);
        if (strlen($html) > self::MAX_HTML || substr_count($html, '<') > self::MAX_TAGS) {
            throw new TooComplex('html');
        }
        // Count the attributes after every "<x", even inside comments or quotes: what libxml takes
        // for a tag depends on context, but it is always one of these. Junk counts as an attribute.
        $attribute = '~\G[\s/]*+(?:[A-Za-z_:.][A-Za-z0-9_:.-]*+(?:\s*+=\s*+(?:"[^"]*+"?+|\'[^\']*+\'?+|[^\s>]*+))?+|[^\s>/]++)~';
        $work = 0;
        $pos = 0;
        while (preg_match('~<[A-Za-z][^\s>/]*+~', $html, $m, PREG_OFFSET_CAPTURE, $pos) === 1) {
            $pos = $m[0][1] + 2;                    // look inside this tag too
            $end = $m[0][1] + strlen($m[0][0]);
            $n = preg_match_all($attribute, $html, $a, PREG_PATTERN_ORDER, $end);
            $work += strlen($m[0][0]) + ($n ? strlen(implode('', $a[0])) : 0);
            if ($n === false || $n >= self::MAX_ATTRIBUTES || $work > self::MAX_SCAN) {
                throw new TooComplex('html');
            }
        }
        return $html;
    }

    private function tick(): void
    {
        if ((++$this->steps & 63) === 0 && microtime(true) > $this->deadline) {
            throw new TooComplex('time');
        }
    }

    private function dom(string $html): void
    {
        if (trim($html) === '') {
            return;
        }
        // Pure ASCII input cannot be re-decoded by a hostile <meta charset>.
        $html = function_exists('mb_encode_numericentity')
            ? mb_encode_numericentity($html, [0x80, 0x10FFFF, 0, 0x1FFFFF], 'UTF-8')
            : '<?xml encoding="UTF-8">' . $html;
        $doc = new \DOMDocument();
        $prev = libxml_use_internal_errors(true);
        $doc->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        foreach ($doc->getElementsByTagName('style') as $style) {
            $this->tick();
            $this->css->addSheet($style->textContent);
        }
        if ($doc->documentElement !== null) {
            $this->walk($doc->documentElement, [
                'font' => 16.0, 'visible' => true, 'pre' => false, 'alpha' => 1.0,
                'color' => [0, 0, 0, 1.0], 'fill' => null, 'link' => [0, 0, 238, 1.0],
                'bg' => [255, 255, 255], 'image' => false,
            ], 0);
        }
    }

    private function walk(\DOMNode $node, array $ctx, int $depth): void
    {
        $this->tick();
        if ($node instanceof \DOMText) {
            $this->text($node->data, $ctx);
            return;
        }
        if (!$node instanceof \DOMElement) {
            return;
        }
        $tag = strtolower($node->nodeName);
        if (in_array($tag, self::DROP, true)) {
            return;
        }
        $style = $this->css->forElement($node);
        $parentFont = $ctx['font'];
        $ctx = $this->context($node, $tag, $style, $ctx);
        $verdict = Css::assess($style, $ctx['font'] ?: $parentFont);
        if ($verdict === Css::UNSURE) {
            $this->css->unresolved = true;
        }
        if ($depth > 400 || $verdict === Css::HIDDEN || $node->hasAttribute('popover')
            || ($node->hasAttribute('hidden') && !isset($style['display']))
            || ($tag === 'dialog' && !$node->hasAttribute('open'))) {
            $this->countHidden($node->textContent);
            return;
        }

        if ($tag === 'br') {
            $this->out .= "\n";
            return;
        }
        if ($tag === 'hr') {
            $this->out .= "\n---\n";
            return;
        }
        if ($tag === 'img') {
            $this->image($node, $style, $ctx);
            return;
        }
        $block = in_array($tag, self::BLOCK, true);
        if ($block) {
            $this->newline();
        }
        if ($tag === 'li') {
            $this->out .= '- ';
        }
        $start = strlen($this->out);
        $closed = $tag === 'details' && !$node->hasAttribute('open');
        foreach ($node->childNodes as $child) {
            if ($closed && strtolower($child->nodeName) !== 'summary') {
                $this->countHidden($child->textContent);    // visible only after a click
            } else {
                $this->walk($child, $ctx, $depth + 1);
            }
        }
        if ($tag === 'a' && $node->hasAttribute('href')) {
            $this->link($node, $start);
        }
        if ($tag === 'td' || $tag === 'th') {
            $this->out .= ' ';
        }
        if ($block) {
            $this->newline();
            if ($tag === 'p' || $tag === 'table' || $tag[0] === 'h') {
                $this->out .= "\n";
            }
        }
    }

    /** Inherited properties. Children may override them, so text is judged piece by piece. */
    private function context(\DOMElement $el, string $tag, array $style, array $ctx): array
    {
        $attr = static fn (string $name): string => strtolower(trim($el->getAttribute($name)));

        $size = $style['font-size'] ?? '';
        $ctx['font'] = Css::px($size, $ctx['font'], $ctx['font'])
            ?? (in_array($size, ['', '?', 'inherit', 'unset', 'smaller', 'larger'], true) ? $ctx['font'] : 16.0);

        if (isset($style['visibility']) && !in_array($style['visibility'], ['inherit', 'unset', '?'], true)) {
            $ctx['visible'] = !in_array($style['visibility'], ['hidden', 'collapse'], true);
        }
        $ctx['alpha'] *= max(0.0, min(1.0, Css::number($style['opacity'] ?? '1')));

        $bg = $style['background-color'] ?? $attr('bgcolor');
        if ($bg === '?') {
            $ctx['bg'] = null;
        } elseif ($bg !== '' && ($c = Css::color($bg)) !== null) {
            $ctx['bg'] = $c[3] >= 1 ? [$c[0], $c[1], $c[2]] : ($ctx['bg'] === null ? null : self::blend($c, $c[3], $ctx['bg']));
            $ctx['image'] = $ctx['image'] && $c[3] < 1;
        }
        if (!in_array($style['background-image'] ?? 'none', ['none', 'initial', 'unset', 'inherit'], true) || $attr('background') !== '') {
            $ctx['image'] = true;
        }

        if ($tag === 'body' && $attr('link') !== '') {
            $ctx['link'] = Css::color($attr('link')) ?? $ctx['link'];
        }
        $fg = $style['color'] ?? ($tag === 'font' ? $attr('color') : ($tag === 'body' ? $attr('text') : ''));
        if ($fg === '?') {
            $ctx['color'] = null;
        } elseif ($fg === 'initial') {
            $ctx['color'] = [0, 0, 0, 1.0];
        } elseif (($c = Css::color($fg)) !== null) {
            $ctx['color'] = $c;
        } elseif ($tag === 'a' && $fg === '' && $el->hasAttribute('href')) {
            $ctx['color'] = $ctx['link'];           // not inherited from the parent
        }
        if (isset($style['text-fill-color'])) {
            $ctx['fill'] = Css::color($style['text-fill-color']);
        }
        $ctx['pre'] = $ctx['pre'] || $tag === 'pre' || str_starts_with($style['white-space'] ?? '', 'pre');
        return $ctx;
    }

    /** @return array{0:float,1:float,2:float} */
    private static function blend(array $top, float $alpha, array $under): array
    {
        return array_map(static fn (int $i): float => $alpha * $top[$i] + (1 - $alpha) * $under[$i], [0, 1, 2]);
    }

    private function isHidden(array $ctx): bool
    {
        if (!$ctx['visible'] || $ctx['font'] < self::MIN_FONT_PX || $ctx['alpha'] <= 0.1) {
            return true;
        }
        $fg = $ctx['fill'] ?? $ctx['color'];
        if ($fg === null) {
            return false;                           // unknown colour, already reported as unresolved
        }
        $alpha = $fg[3] * $ctx['alpha'];
        if ($alpha <= 0.1) {
            return true;
        }
        if ($ctx['bg'] === null) {
            return false;
        }
        $shown = self::blend($fg, $alpha, $ctx['bg']);
        $contrast = Css::contrast($shown, $ctx['bg']);
        if ($contrast >= 1.5) {
            return false;
        }
        $distance = max(abs($shown[0] - $ctx['bg'][0]), abs($shown[1] - $ctx['bg'][1]), abs($shown[2] - $ctx['bg'][2]));
        if ($contrast < 1.3 && $distance < 60 && !$ctx['image']) {
            return true;
        }
        $this->css->unresolved = true;              // hard to read, or readable only if an image loads
        return false;
    }

    private function text(string $s, array $ctx): void
    {
        if (trim($s) !== '' && $this->isHidden($ctx)) {
            $this->countHidden($s);
            return;
        }
        if (!$ctx['pre']) {
            $s = (string) preg_replace('/[ \t\r\n\f]+/', ' ', $s);
            if ($s !== '' && $s[0] === ' ' && ($this->out === '' || str_ends_with($this->out, ' ') || str_ends_with($this->out, "\n"))) {
                $s = substr($s, 1);
            }
        }
        $this->out .= $s;
    }

    /** People rarely see alt text, so it is labelled. On tiny or hidden images it is dropped. */
    private function image(\DOMElement $img, array $style, array $ctx): void
    {
        $alt = Text::line($img->getAttribute('alt'), 200);
        if ($alt === '') {
            return;
        }
        $tiny = false;
        foreach (['width', 'height'] as $k) {
            $n = Css::px($style[$k] ?? strtolower(trim($img->getAttribute($k))), 16.0, 1000.0);
            $tiny = $tiny || ($n !== null && $n <= 3);
        }
        if ($tiny || $this->isHidden($ctx)) {
            $this->countHidden($alt);
            return;
        }
        $this->out .= '[image alt: ' . $alt . ']';
    }

    private function countHidden(string $s): void
    {
        [$s, $n] = Text::stripInvisible($s);
        $this->invisible += $n;
        $s = trim((string) preg_replace('/[\s\x{00A0}]+/u', ' ', $s));
        if ($s !== '') {
            $this->hiddenSegments++;
            $this->hiddenChars += function_exists('mb_strlen') ? mb_strlen($s, 'UTF-8') : strlen($s);
        }
    }

    private function newline(): void
    {
        $this->out = rtrim($this->out, ' ');
        if ($this->out !== '' && !str_ends_with($this->out, "\n")) {
            $this->out .= "\n";
        }
    }

    private function link(\DOMElement $a, int $start): void
    {
        $label = Text::line(substr($this->out, $start), 300);
        if ($label === '') {
            if ($a->getElementsByTagName('img')->length === 0) {
                return;                             // nothing visible to click
            }
            $this->out .= '[image]';
            $label = '[image]';
        }
        $url = Links::normalize($a->getAttribute('href'));
        if ($url === '' || $url[0] === '#') {
            return;
        }
        $scheme = preg_match('/^([a-z][a-z0-9+.-]*):/i', $url, $m) === 1 ? strtolower($m[1]) : '';
        $this->linkCount++;
        if (!in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
            $this->out .= $scheme === '' ? ' [relative link removed]' : ' [unsafe ' . substr($scheme, 0, 20) . ' link removed]';
            return;
        }
        $shown = Links::display($url);
        if (count($this->links) < self::MAX_LINKS) {
            $this->links[] = ['text' => $label, 'url' => $shown] + Links::inspect($label, $url);
        }
        if ($label !== $shown) {
            $this->out = rtrim($this->out) . ' [' . $shown . ']';
        }
    }
}
