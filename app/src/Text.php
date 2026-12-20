<?php
declare(strict_types=1);

namespace MailApi;

/** Charset conversion, MIME header decoding and removal of invisible characters. */
final class Text
{
    /** Characters that render as nothing (or reorder text) and can smuggle instructions. */
    private const INVISIBLE = '/[\x{0000}-\x{0008}\x{000B}\x{000C}\x{000E}-\x{001F}\x{007F}-\x{009F}\x{00AD}\x{034F}\x{061C}'
        . '\x{115F}\x{1160}\x{17B4}\x{17B5}\x{180B}-\x{180F}\x{200B}-\x{200F}\x{202A}-\x{202E}\x{2060}-\x{206F}'
        . '\x{2800}\x{3164}\x{FE00}-\x{FE0F}\x{FEFF}\x{FFA0}\x{FFF9}-\x{FFFB}\x{1BCA0}-\x{1BCA3}\x{1D173}-\x{1D17A}'
        . '\x{E0000}-\x{E0FFF}]/u';

    /** Convert bytes in a sender-declared charset to valid UTF-8. Never fails. */
    public static function utf8(string $s, string $charset = ''): string
    {
        $cs = strtolower(trim($charset));
        if (preg_match('/^[a-z0-9._:-]{1,40}$/D', $cs) !== 1) {
            $cs = '';
        }
        if (in_array($cs, ['iso-8859-1', 'latin1', 'us-ascii', 'ascii', ''], true)) {
            // Same as browsers: Latin-1 means Windows-1252. Unlabelled 8-bit text is often UTF-8.
            if (preg_match('//u', $s) === 1 && $cs !== 'iso-8859-1' && $cs !== 'latin1') {
                return $s;
            }
            $cs = 'windows-1252';
        }
        if ($cs === 'utf8' || $cs === 'utf-8') {
            return self::scrub($s);
        }
        if (function_exists('mb_convert_encoding')) {
            try {
                return self::scrub((string) @mb_convert_encoding($s, 'UTF-8', $cs));
            } catch (\ValueError) {
                // not an mbstring charset; try iconv
            }
        }
        if (function_exists('iconv')) {
            $r = @iconv($cs, 'UTF-8//IGNORE', $s);
            if (is_string($r) && ($r !== '' || $s === '')) {
                return self::scrub($r);
            }
        }
        return self::scrub($s);
    }

    private static function scrub(string $s): string
    {
        if (preg_match('//u', $s) === 1) {
            return $s;
        }
        if (function_exists('mb_scrub')) {
            return mb_scrub($s, 'UTF-8');
        }
        return (string) preg_replace('/[^\x09\x0A\x0D\x20-\x7E]/', '?', $s);
    }

    /** @return array{0:string,1:int} cleaned text and number of characters removed */
    public static function stripInvisible(string $s): array
    {
        $s = self::scrub($s);
        $s = (string) preg_replace('/\r\n?|\x{2028}|\x{2029}|\x{0085}/u', "\n", $s);
        $n = 0;
        $s = (string) preg_replace(self::INVISIBLE, '', $s, -1, $n);
        return [$s, $n];
    }

    /** One clean line, for headers, names and link labels. */
    public static function line(string $s, int $max = 500): string
    {
        [$s] = self::stripInvisible($s);
        return self::cut(trim((string) preg_replace('/\s+/u', ' ', $s)), $max);
    }

    public static function cut(string $s, int $maxChars): string
    {
        if (strlen($s) <= $maxChars) {
            return $s;
        }
        // Cut on bytes first (at most 4 per character) so that huge input stays cheap.
        $head = (string) preg_replace('/[\xC0-\xFF][\x80-\xBF]*$/D', '', substr($s, 0, $maxChars * 4));
        $s = strlen($s) > $maxChars * 4 ? $head : $s;
        if (function_exists('mb_substr')) {
            return mb_substr($s, 0, $maxChars, 'UTF-8');
        }
        return function_exists('iconv_substr') ? (string) iconv_substr($s, 0, $maxChars, 'UTF-8') : $s;
    }

    /** Decode RFC 2047 encoded words and return one clean UTF-8 line. */
    public static function header(string $raw, int $max = 500): string
    {
        $raw = self::utf8(substr($raw, 0, 20000));          // a header can be megabytes long
        // White space between two adjacent encoded words is not part of the text.
        $raw = (string) preg_replace('/(\?=)\s+(=\?[^?\s]+\?[BbQq]\?)/', '$1$2', $raw);
        $out = preg_replace_callback('/=\?([^?\s*]+)(?:\*[^?\s]*)?\?([BbQq])\?([^?]*)\?=/', static function (array $m): string {
            $bytes = strtoupper($m[2]) === 'B'
                ? (string) base64_decode($m[3])
                : quoted_printable_decode(str_replace('_', '=20', $m[3]));
            return self::utf8($bytes, $m[1]);
        }, $raw);
        return self::line((string) $out, $max);
    }

    /**
     * Parse a raw header block.
     * @return array<string,string[]> lower-case name => raw unfolded values, in order
     */
    public static function parseHeaders(string $raw): array
    {
        $raw = (string) preg_replace('/\r\n?/', "\n", $raw);
        $raw = explode("\n\n", $raw, 2)[0];
        $raw = (string) preg_replace('/\n[ \t]+/', ' ', $raw);
        $out = [];
        foreach (explode("\n", $raw) as $line) {
            if (preg_match('/^([!-9;-~]+):(.*)$/', $line, $m) === 1) {
                $out[strtolower($m[1])][] = trim($m[2]);
            }
        }
        return $out;
    }
}
