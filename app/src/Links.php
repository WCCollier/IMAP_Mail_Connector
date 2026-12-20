<?php
declare(strict_types=1);

namespace MailApi;

/** Link targets: normalise them the way a browser does, then look for signs of deception. */
final class Links
{
    private const MAX_URL = 2000;
    /** "report.pdf" or "Node.js" in a label is not a domain. */
    private const NOT_TLDS = ['pdf', 'js', 'html', 'htm', 'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'csv', 'txt', 'png', 'jpg', 'jpeg', 'gif', 'json', 'xml'];

    /** Browsers read "https:\\host", "https:host" and "\" in the path all as if written with "/". */
    public static function normalize(string $url): string
    {
        [$url] = Text::stripInvisible($url);
        $url = (string) preg_replace('/\s+/u', '', $url);
        if (preg_match('~^(https?):[/\\\\]*(.*)$~is', $url, $m) === 1) {
            preg_match('~^([^?#]*)(.*)$~s', $m[2], $p);
            $url = strtolower($m[1]) . '://' . str_replace('\\', '/', $p[1]) . $p[2];
        }
        return $url;
    }

    /** Escape the brackets used as markers and cap the length. */
    public static function display(string $url): string
    {
        $url = str_replace(['[', ']', '<', '>', '"'], ['%5B', '%5D', '%3C', '%3E', '%22'], $url);
        return strlen($url) > self::MAX_URL ? Text::cut($url, self::MAX_URL) . '...(truncated)' : $url;
    }

    private static function authority(string $url): string
    {
        return preg_match('~^https?://([^/?#]*)~', $url, $m) === 1 ? $m[1] : '';
    }

    public static function host(string $url): string
    {
        $a = self::authority($url);
        $at = strrpos($a, '@');
        $host = strtolower((string) preg_replace('/:\d*$/D', '', $at === false ? $a : substr($a, $at + 1)));
        return (string) preg_replace('/^www\.|\.$/', '', rawurldecode($host));
    }

    /**
     * @param string $url normalised
     * @return array{host_mismatch:bool,warnings:string[]}
     */
    public static function inspect(string $label, string $url): array
    {
        $host = self::host($url);
        $warnings = [];
        if (str_contains(self::authority($url), '@')) {
            $warnings[] = 'user_info_in_url';               // https://bank.example@evil.example/
        }
        if (str_contains($host, 'xn--') || preg_match('/[^\x00-\x7f]/', $host) === 1) {
            $warnings[] = 'international_host';
        }
        if (preg_match('/(?=[\p{L}\p{N}.-]{0,64}\p{Latin})[\p{L}\p{N}.-]{0,64}[\p{Cyrillic}\p{Greek}\p{Armenian}\p{Cherokee}]/u', $label . ' ' . $host) === 1) {
            $warnings[] = 'mixed_scripts';                  // "paypal" with a Cyrillic letter
        }
        $mismatch = false;
        preg_match_all('/(?<![\p{L}\p{N}_@.-])(?:[\p{L}\p{N}][\p{L}\p{N}-]{0,62}\.){1,10}(\p{L}{2,24})(?![\p{L}\p{N}_@-])/u', $label, $m, PREG_SET_ORDER);
        foreach (array_slice($m, 0, 20) as $d) {
            $shown = function_exists('mb_strtolower') ? mb_strtolower($d[0], 'UTF-8') : strtolower($d[0]);
            $shown = (string) preg_replace('/^www\./', '', $shown);
            if ($host !== '' && !in_array(strtolower($d[1]), self::NOT_TLDS, true)
                && $host !== $shown && !str_ends_with($host, '.' . $shown) && !str_ends_with($shown, '.' . $host)) {
                $mismatch = true;
            }
        }
        return ['host_mismatch' => $mismatch, 'warnings' => $warnings];
    }
}
