<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Works on a plain-array MIME tree (see ImapMailbox::structure):
 * ['type','subtype','encoding','bytes','params'=>[],'disposition','dparams'=>[],'parts'=>[]]
 */
final class Mime
{
    private const MAX_PARTS = 200;
    private const MAX_DEPTH = 9;

    /**
     * Number every leaf the way IMAP does.
     *
     * $leaves: each leaf gets section, filename, is_attachment, alt (number of the enclosing
     * multipart/alternative, or '') and branch (which alternative it belongs to).
     * $ambiguous: the structure is one that mail programs show differently, so a person may see
     * other text than the bot. $truncated: there are more parts than are listed.
     *
     * @return array{leaves:list<array>,ambiguous:bool,truncated:bool}
     */
    public static function analyze(array $root): array
    {
        $r = ['leaves' => [], 'ambiguous' => false, 'truncated' => false];
        if ($root['type'] !== 'multipart') {
            self::leaf($root, '1', '', 0, false, $r);
        } else {
            self::collect($root, '', '', 0, $r, 0);
        }
        // More than one alternative with the same kind of text: programs pick only one.
        $seen = [];
        foreach ($r['leaves'] as $p) {
            if ($p['alt'] !== '' && !$p['is_attachment']) {
                $seen[$p['alt']][$p['subtype']][$p['branch']] = true;
            }
        }
        foreach ($seen as $types) {
            foreach ($types as $branches) {
                $r['ambiguous'] = $r['ambiguous'] || count($branches) > 1;
            }
        }
        return $r;
    }

    private static function collect(array $node, string $prefix, string $alt, int $branch, array &$r, int $depth): void
    {
        $alternative = $node['subtype'] === 'alternative';
        $starts = $alternative && $alt === '';
        if ($alternative && !$starts) {
            $r['ambiguous'] = true;                         // alternatives inside an alternative
        }
        $alt = $starts ? 'alt' . $prefix : $alt;
        foreach (array_values($node['parts']) as $i => $part) {
            $section = $prefix . ($i + 1);
            $b = $starts ? $i : $branch;
            if (count($r['leaves']) >= self::MAX_PARTS) {
                $r['truncated'] = true;
                return;
            }
            // message/rfc822 stays one attachment: forwarded mail is never merged into the body.
            if ($part['type'] === 'multipart' && $part['parts'] !== [] && $depth < self::MAX_DEPTH) {
                self::collect($part, $section . '.', $alt, $b, $r, $depth + 1);
            } else {
                $r['truncated'] = $r['truncated'] || $part['type'] === 'multipart';
                self::leaf($part, $section, $alt, $b, $node['subtype'] === 'related' && $i > 0, $r);
            }
        }
    }

    /** @param bool $extra a later part of multipart/related, which programs do not show by itself */
    private static function leaf(array $p, string $section, string $alt, int $branch, bool $extra, array &$r): void
    {
        $p['section'] = $section;
        $p['alt'] = $alt;
        $p['branch'] = $branch;
        $p['filename'] = self::filename($p);
        $text = $p['type'] === 'text' && in_array($p['subtype'], ['plain', 'html'], true);
        $named = $p['filename'] !== null;
        $detached = $p['disposition'] === 'attachment';
        // A name does not stop mail programs from showing a text part as the message itself.
        $expected = $alt !== '' || $section === '1' || str_ends_with($section, '.1');
        $p['is_attachment'] = !$text || $detached || $extra || ($named && !$expected);
        if ($text && ($extra || ($alt !== '' && ($named || $detached)) || ($named && $expected && !$detached))) {
            $r['ambiguous'] = true;
        }
        $r['leaves'][] = $p;
    }

    /** Display only: this value is never used as a path. */
    private static function filename(array $p): ?string
    {
        foreach ([[$p['dparams'], 'filename'], [$p['params'], 'name']] as [$params, $key]) {
            $v = $params[$key] ?? null;
            if ($v === null && isset($params[$key . '*'])) {
                $x = explode("'", $params[$key . '*'], 3);
                $v = count($x) === 3 ? Text::utf8(rawurldecode($x[2]), $x[0]) : $params[$key . '*'];
            }
            if ($v === null) {                                      // RFC 2231 continuations
                $joined = '';
                for ($i = 0; $i < 20; $i++) {
                    $seg = $params["$key*$i"] ?? (isset($params["$key*$i*"]) ? rawurldecode($params["$key*$i*"]) : null);
                    if ($seg === null) {
                        break;
                    }
                    $joined .= $seg;
                }
                $v = $joined === '' ? null : (preg_match("/^([A-Za-z0-9-]+)'[^']*'(.*)$/s", $joined, $m) === 1 ? Text::utf8($m[2], $m[1]) : $joined);
            }
            if ($v !== null) {
                $v = Text::header($v, 255);
                $v = trim((string) preg_replace('~[/\\\\:*?"<>|]+~', '_', $v), ' .');
                return $v === '' ? 'unnamed' : Text::cut($v, 150);
            }
        }
        return null;
    }

    public static function decode(string $data, string $encoding): string
    {
        return match ($encoding) {
            'base64' => (string) base64_decode($data),              // not strict: skips stray characters
            'quoted-printable' => quoted_printable_decode($data),
            default => $data,
        };
    }

    /** Sender-claimed type, reduced to safe characters. */
    public static function claimedType(array $p): string
    {
        return substr((string) preg_replace('/[^a-z0-9.+-]/', '', $p['type']), 0, 60) . '/'
            . substr((string) preg_replace('/[^a-z0-9.+-]/', '', $p['subtype']), 0, 100);
    }
}
