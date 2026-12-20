<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Builds the RFC 5322 / MIME text of an outgoing message. Pure: no I/O.
 *
 * - text only        -> text/plain; charset=utf-8, quoted-printable
 * - text and html    -> multipart/alternative (plain first, html last)
 * - html only        -> multipart/alternative with a plain part made by HtmlToText, so every client and spam
 *                       filter gets a text alternative. If the conversion fails, the text is "(HTML message)".
 * Bcc recipients never appear in the headers. All lines end in CRLF. Inputs were validated by SendRequest;
 * header values are checked again here, because this is the last step before the wire.
 */
final class MessageBuilder
{
    /** @return array{message:string,message_id:string,date:string} */
    public static function build(SendRequest $r, string $from, int $now, ?string $boundary = null, ?string $idPart = null): array
    {
        $domain = substr($from, (int) strrpos($from, '@') + 1);
        $messageId = '<' . ($idPart ?? bin2hex(random_bytes(16))) . '@' . $domain . '>';
        $date = gmdate('D, d M Y H:i:s', $now) . ' +0000';

        $h = [
            self::header('Date', $date),
            self::header('From', self::mailbox($from, $r->fromName)),
            self::header('To', self::addressList($r->to)),
        ];
        if ($r->cc !== []) {
            $h[] = self::header('Cc', self::addressList($r->cc));
        }
        if ($r->replyTo !== []) {
            $h[] = self::header('Reply-To', self::addressList($r->replyTo));
        }
        $h[] = self::header('Subject', self::encodeText($r->subject, 9));
        $h[] = self::header('Message-ID', $messageId);
        if ($r->inReplyTo !== null) {
            $h[] = self::header('In-Reply-To', $r->inReplyTo);
        }
        if ($r->references !== []) {
            $h[] = self::header('References', self::fold(implode(' ', $r->references), 12));
        }
        $h[] = 'MIME-Version: 1.0';

        $text = $r->text;
        $html = $r->html;
        if ($text === null) {
            try {
                $text = HtmlToText::convert((string) $html, 3.0)['text'];
            } catch (\Throwable) {
                $text = '';
            }
            $text = $text === '' ? '(HTML message)' : $text;
        }
        if ($html === null) {
            $h[] = 'Content-Type: text/plain; charset=utf-8';
            $h[] = 'Content-Transfer-Encoding: quoted-printable';
            $body = self::qp($text);
        } else {
            $boundary ??= '=_mapi_' . bin2hex(random_bytes(12));
            if (str_contains($text, $boundary) || str_contains($html, $boundary)) {
                $boundary .= bin2hex(random_bytes(4));
            }
            $h[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "This is a multi-part message in MIME format.\r\n"
                . "--$boundary\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . self::qp($text) . "\r\n"
                . "--$boundary\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: quoted-printable\r\n\r\n" . self::qp($html) . "\r\n"
                . "--$boundary--\r\n";
        }
        $message = implode("\r\n", $h) . "\r\n\r\n" . $body;
        return ['message' => rtrim($message, "\r\n") . "\r\n", 'message_id' => $messageId, 'date' => $date];
    }

    /** One header line (possibly folded). A line break or NUL in a value is a bug in the caller. */
    private static function header(string $name, string $value): string
    {
        if (preg_match('/[\x00\r\n]/', $name) === 1 || preg_match('/[\x00\r\n]/', str_replace("\r\n ", '', $value)) === 1) {
            throw new \LogicException('header injection');
        }
        return $name . ': ' . $value;
    }

    private static function normalize(string $s): string
    {
        return (string) preg_replace('/\r\n|\r|\n/', "\r\n", $s);
    }

    private static function qp(string $s): string
    {
        return rtrim(quoted_printable_encode(self::normalize($s)), "\r\n");
    }

    /** @param string[] $list */
    private static function addressList(array $list): string
    {
        return self::fold(implode(', ', $list), 4, ',');
    }

    /** Display name (RFC 2047 or quoted when needed) plus <address>. */
    public static function mailbox(string $address, ?string $name): string
    {
        if ($name === null || $name === '') {
            return $address;
        }
        if (preg_match('/[^\x20-\x7e]/', $name) === 1) {
            return self::encodeText($name, 6) . " <$address>";
        }
        if (preg_match('/^[A-Za-z0-9!#$%&\'*+\/=?^_`{|}~ -]+$/D', $name) !== 1) {
            $name = '"' . addcslashes($name, '"\\') . '"';
        }
        return "$name <$address>";
    }

    /**
     * RFC 2047 encoded-words (UTF-8, base64) when the text is not plain ASCII; otherwise the text folded
     * at spaces. Each encoded word is at most 72 characters and never splits a UTF-8 character.
     * @param int $used characters already on the first line (the header name)
     */
    public static function encodeText(string $s, int $used = 0): string
    {
        if (preg_match('/[^\x20-\x7e]/', $s) !== 1) {
            return self::fold($s, $used);
        }
        $chars = preg_split('//u', $s, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $words = [];
        $cur = '';
        foreach ($chars as $c) {
            if (strlen($cur) + strlen($c) > 42) {
                $words[] = $cur;
                $cur = '';
            }
            $cur .= $c;
        }
        if ($cur !== '') {
            $words[] = $cur;
        }
        return implode("\r\n ", array_map(static fn (string $w): string => '=?UTF-8?B?' . base64_encode($w) . '?=', $words));
    }

    /** Fold at $sep (default: spaces) so lines stay at most 76 characters where possible. */
    private static function fold(string $s, int $used = 0, string $sep = ' '): string
    {
        $parts = $sep === ' ' ? explode(' ', $s) : array_map('trim', explode($sep, $s));
        $lines = [];
        $line = '';
        $width = 76 - $used;
        foreach ($parts as $i => $p) {
            $piece = $sep === ' ' ? $p : $p . ($i < count($parts) - 1 ? $sep : '');
            $glue = $line === '' ? '' : ' ';
            if ($line !== '' && strlen($line) + strlen($glue . $piece) > $width) {
                $lines[] = $line;
                $line = $piece;
                $width = 76 - 1;
            } else {
                $line .= $glue . $piece;
            }
        }
        $lines[] = $line;
        return implode("\r\n ", $lines);
    }
}
