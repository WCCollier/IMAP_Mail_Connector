<?php
declare(strict_types=1);

namespace MailApi;

/** Turns mailbox data into the meta/content items returned by the API. */
final class MessageReader
{
    /** Response key => header name. Every one of these is sender-controlled. */
    private const HEADERS = [
        'from' => 'from', 'to' => 'to', 'cc' => 'cc', 'reply_to' => 'reply-to', 'subject' => 'subject', 'date' => 'date',
        'message_id' => 'message-id', 'in_reply_to' => 'in-reply-to', 'references' => 'references',
        'return_path' => 'return-path', 'list_unsubscribe' => 'list-unsubscribe',
        'authentication_results' => 'authentication-results',
    ];

    /** Headers that can carry a code or link. The others are identifiers and dates. */
    private const REDACTED_HEADERS = ['from', 'to', 'cc', 'reply_to', 'list_unsubscribe'];

    public function __construct(private readonly Config $config)
    {
    }

    /** Most bytes of a message header block that are looked at when only List-Unsubscribe is wanted. */
    private const UNSUBSCRIBE_HEADER_BYTES = 65536;
    /** Most characters kept of each unsubscribe value. */
    private const UNSUBSCRIBE_CHARS = 1000;

    /**
     * The raw, cleaned List-Unsubscribe and List-Unsubscribe-Post values of one message, for lists.
     * Header fetches never set \Seen (lists open the folder read-only, and nothing here reads a body).
     * Link targets inside <...> get the same normalising as body links (Links::normalize and display).
     * Redaction is applied later, in summary(), where the Redactor exists.
     * @return array{list_unsubscribe:?string,list_unsubscribe_post:?string}
     */
    public function unsubscribe(Mailbox $box, int $uid): array
    {
        try {
            $raw = Text::parseHeaders(substr($box->header($uid), 0, self::UNSUBSCRIBE_HEADER_BYTES));
        } catch (ApiError $e) {
            if ($e->errorCode !== 'message_not_found') {
                throw $e;
            }
            $raw = [];                      // deleted by another program since the listing was read
        }
        $one = static function (string $name, bool $links) use ($raw): ?string {
            if (!isset($raw[$name])) {
                return null;
            }
            $v = Text::header($raw[$name][0], self::UNSUBSCRIBE_CHARS);
            if ($links) {
                // RFC 2369 allows http, https and mailto targets; anything else is not a way to unsubscribe.
                $v = (string) preg_replace_callback('/<([^<>]{1,2000})>/', static function (array $m): string {
                    $url = Links::normalize($m[1]);
                    return preg_match('~^(?:https?://|mailto:)~i', $url) === 1 ? '<' . Links::display($url) . '>' : '<unsupported-link-removed>';
                }, $v);
                $v = Text::cut($v, self::UNSUBSCRIBE_CHARS);
            }
            return $v === '' ? null : $v;
        };
        return ['list_unsubscribe' => $one('list-unsubscribe', true), 'list_unsubscribe_post' => $one('list-unsubscribe-post', false)];
    }

    /**
     * One row for lists, searches and the digest.
     * @param array{list_unsubscribe:?string,list_unsubscribe_post:?string}|null $unsubscribe from unsubscribe(); null leaves the fields out
     */
    public function summary(array $ov, bool $redact, ?array $unsubscribe = null): array
    {
        $c = [
            'from' => Text::header($ov['from']),
            'to' => Text::header($ov['to']),
            'subject' => Text::header($ov['subject']),
            'date_header' => Text::header($ov['date'], 100),
        ];
        $r = null;
        if ($redact) {
            $r = new Redactor([$c['subject'], $c['from']], false);
            $c['subject'] = $r->subject($c['subject']);
            $c['from'] = $r->apply($c['from']);
        }
        foreach ($unsubscribe ?? [] as $key => $value) {
            // Same rule as /v1/message, where list_unsubscribe is among the redacted headers.
            $c[$key] = $value !== null && $r !== null ? $r->apply($value) : $value;
        }
        return ['untrusted' => true, 'meta' => self::flags($ov) + ['redaction' => self::redaction($redact, $r)], 'content' => $c];
    }

    private static function flags(array $ov): array
    {
        return [
            'uid' => $ov['uid'],
            'received_at' => $ov['udate'] > 0 ? gmdate('Y-m-d\TH:i:s\Z', $ov['udate']) : null,
            'size' => $ov['size'],
            'seen' => $ov['seen'],
            'flagged' => $ov['flagged'],
            'answered' => $ov['answered'],
            'deleted' => $ov['deleted'],
        ];
    }

    private static function redaction(bool $enabled, ?Redactor $r): array
    {
        return [
            'enabled' => $enabled,
            'applied' => $r !== null && $r->codes + $r->links > 0,
            'codes' => $r->codes ?? 0,
            'links' => $r->links ?? 0,
        ];
    }

    /** Full message: headers, sanitized text, links and attachment list. */
    public function message(Mailbox $box, array $ov, bool $redact): array
    {
        $uid = $ov['uid'];
        $headers = [];
        $raw = Text::parseHeaders($box->header($uid));
        foreach (self::HEADERS as $key => $name) {
            if (isset($raw[$name])) {
                $headers[$key] = Text::header($raw[$name][0], 2000);
            }
        }
        $mime = Mime::analyze($box->structure($uid));
        $leaves = $mime['leaves'];
        $body = $this->body($box, $uid, $leaves);
        $body['meta']['ambiguous_structure'] = $mime['ambiguous'];
        $attachments = [];
        foreach ($leaves as $p) {
            if ($p['is_attachment']) {
                $attachments[] = [
                    'part' => $p['section'],
                    'filename' => $p['filename'],
                    'claimed_type' => Mime::claimedType($p),
                    'encoded_bytes' => $p['bytes'],
                    'inline' => $p['disposition'] === 'inline',
                ];
            }
        }

        $text = $body['text'];
        $links = $body['links'];
        $r = null;
        if ($redact) {
            // Redact the whole text before cutting it, so a cut cannot hide the context words.
            $complete = $text !== '' && $body['meta']['oversize_parts_skipped'] === 0 && !$body['meta']['html_too_complex'];
            $r = new Redactor([$headers['subject'] ?? '', $headers['from'] ?? '', $text], $complete);
            $text = $r->apply($text);
            foreach ($headers as $k => $v) {
                if ($k === 'subject') {
                    $headers[$k] = $r->subject($v);
                } elseif (in_array($k, self::REDACTED_HEADERS, true)) {
                    $headers[$k] = $r->apply($v);
                }
            }
            foreach ($links as &$l) {
                $l['text'] = $r->apply($l['text']);
                $l['url'] = $r->apply($l['url']);
            }
            unset($l);
            foreach ($attachments as &$a) {
                $a['filename'] = $a['filename'] === null ? null : $r->apply($a['filename']);
            }
            unset($a);
        }
        $cut = Text::cut($text, $this->config->get('max_body_chars'));
        return [
            'untrusted' => true,
            'meta' => self::flags($ov) + [
                'body' => $body['meta'] + ['truncated' => $cut !== $text],
                'attachment_count' => count($attachments),
                'parts_truncated' => $mime['truncated'],
                'redaction' => self::redaction($redact, $r),
            ],
            'content' => ['headers' => $headers, 'body_text' => $cut, 'links' => $links, 'attachments' => $attachments],
        ];
    }

    /** @return array{text:string,links:array,meta:array} */
    private function body(Mailbox $box, int $uid, array $leaves): array
    {
        $meta = [
            'source' => 'none', 'hidden_segments_removed' => 0, 'hidden_chars_removed' => 0, 'invisible_chars_removed' => 0,
            'unresolved_hiding_css' => false, 'html_parser_missing' => false, 'plain_html_mismatch' => false,
            'link_host_mismatches' => 0, 'link_warnings' => 0, 'links_total' => 0, 'oversize_parts_skipped' => 0,
            'html_too_complex' => false,
        ];
        // Parts of one multipart/alternative compete: programs show the last one they support, so
        // only the last branch with a given kind of text counts. Everything else is joined in order.
        $last = [];
        foreach ($leaves as $p) {
            if (!$p['is_attachment'] && $p['alt'] !== '') {
                $last[$p['alt']][$p['subtype']] = $p['branch'];
            }
        }
        $groups = [];
        $budget = $this->config->get('max_text_bytes');     // for the whole message, not per part
        foreach ($leaves as $p) {
            if ($p['is_attachment'] || ($p['alt'] !== '' && $last[$p['alt']][$p['subtype']] !== $p['branch'])) {
                continue;
            }
            $budget -= $p['bytes'];
            if ($budget < 0) {
                $budget += $p['bytes'];
                $meta['oversize_parts_skipped']++;
                continue;
            }
            $s = Text::utf8(Mime::decode($box->part($uid, $p['section']), $p['encoding']), $p['params']['charset'] ?? '');
            $groups[$p['alt'] !== '' ? $p['alt'] : 'part' . $p['section']][$p['subtype']][] = $s;
        }
        $seconds = (float) $this->config->get('max_html_seconds');
        $texts = [];
        $links = [];
        $sources = [];
        foreach ($groups as $g) {
            $plain = null;
            $html = null;
            if (isset($g['plain'])) {
                [$plain, $plainInvisible] = Text::stripInvisible(implode("\n\n", $g['plain']));
            }
            if (isset($g['html'])) {
                $start = microtime(true);
                try {
                    $html = HtmlToText::convert(implode("\n<hr>\n", $g['html']), max(0.01, $seconds));
                } catch (TooComplex) {
                    $meta['html_too_complex'] = true;       // falls back to the plain part, if there is one
                }
                $seconds -= microtime(true) - $start;
            }
            if ($html !== null) {
                $meta['hidden_segments_removed'] += $html['hidden_segments'];
                $meta['hidden_chars_removed'] += $html['hidden_chars'];
                $meta['unresolved_hiding_css'] = $meta['unresolved_hiding_css'] || $html['unresolved_hiding_css'];
                $meta['html_parser_missing'] = $meta['html_parser_missing'] || $html['degraded'];
            }
            if ($plain !== null && $html !== null && self::differs($plain, $html['text'])) {
                $meta['plain_html_mismatch'] = true;
            }
            $useHtml = $html !== null && $html['text'] !== ''
                && ($this->config->get('body_preference') === 'html' || trim((string) $plain) === '');
            if ($useHtml) {
                $texts[] = $html['text'];
                $links = [...$links, ...$html['links']];
                $meta['links_total'] += $html['links_total'];
                $meta['invisible_chars_removed'] += $html['invisible_chars'];
                $sources['html'] = true;
            } elseif (trim((string) $plain) !== '') {
                $texts[] = trim((string) $plain);
                $meta['invisible_chars_removed'] += $plainInvisible ?? 0;
                $sources['plain'] = true;
            }
        }
        $meta['source'] = match (count($sources)) {
            0 => 'none',
            1 => (string) array_key_first($sources),
            default => 'mixed',
        };
        $meta['link_host_mismatches'] = count(array_filter($links, static fn (array $l): bool => $l['host_mismatch']));
        $meta['link_warnings'] = count(array_filter($links, static fn (array $l): bool => $l['warnings'] !== []));
        return ['text' => implode("\n\n", $texts), 'links' => $links, 'meta' => $meta];
    }

    /** True when much of the plain part is missing from the visible HTML, which a human would never see. */
    private static function differs(string $plain, string $html): bool
    {
        $words = static function (string $s): array {
            $s = strtolower((string) preg_replace('~https?://\S+~i', ' ', $s));
            preg_match_all('/[\p{L}\p{N}]{4,}/u', $s, $m);
            return array_flip($m[0]);
        };
        $p = $words($plain);
        $missing = count(array_diff_key($p, $words($html)));
        return $missing >= 5 && $missing > 0.3 * count($p);
    }

    /**
     * @param string $tmpDir private directory for the temporary files
     * @return array{meta:array,content:array,stream:resource}
     */
    public function attachment(Mailbox $box, array $ov, string $section, bool $redact, string $tmpDir): array
    {
        $max = $this->config->get('max_attachment_bytes');
        foreach (Mime::analyze($box->structure($ov['uid']))['leaves'] as $p) {
            if ($p['section'] !== $section || !$p['is_attachment']) {
                continue;
            }
            if ($redact && in_array($p['type'], ['text', 'message'], true)) {
                throw new ApiError(403, 'blocked_by_redaction', 'Text and message attachments are not redacted. They need reveal=1 and the reveal_sensitive scope.');
            }
            // Base64 with line breaks is about 1.37 times the decoded size.
            if ($p['bytes'] > ($p['encoding'] === 'base64' ? $max * 1.4 : $max)) {
                throw new ApiError(413, 'too_large', 'Attachment exceeds the configured size limit.');
            }
            $encoded = PartStream::temp($tmpDir);
            $box->savePart($ov['uid'], $section, $encoded);
            $decoded = PartStream::temp($tmpDir);
            $info = PartStream::decode($encoded, $p['encoding'], $decoded, $max);
            fclose($encoded);
            $r = $redact ? new Redactor([(string) $p['filename']], false) : null;
            return [
                'meta' => ['uid' => $ov['uid'], 'part' => $section] + $info + ['content_scanned_for_secrets' => false],
                'content' => [
                    'filename' => $p['filename'] === null || $r === null ? $p['filename'] : $r->subject($p['filename']),
                    'claimed_type' => Mime::claimedType($p),
                ],
                'stream' => $decoded,
            ];
        }
        throw new ApiError(404, 'part_not_found', 'No such attachment part.');
    }
}
