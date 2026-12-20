<?php
declare(strict_types=1);

namespace MailApi;

/**
 * A validated POST /v1/message/send body. Every failure is 422 and names the field, never its value.
 * The sender is not a field: a client-supplied "from" is refused, so the From address is always the
 * account's own login address.
 */
final class SendRequest
{
    public const FIELDS = ['account', 'to', 'cc', 'bcc', 'reply_to', 'from_name', 'in_reply_to', 'references', 'subject', 'text', 'html'];
    private const LOCAL = "/^[A-Za-z0-9.!#\$%&'*+\\/=?^_`{|}~-]{1,64}\$/D";
    private const DOMAIN = '/^(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z]{2,63}$/D';
    private const MSGID = "~^<[A-Za-z0-9!#\$%&'*+/=?^_`{|}\~.-]{1,200}@[A-Za-z0-9.-]{1,200}>\$~D";
    /** Control characters, DEL, C1, and the Unicode line/paragraph separators. */
    private const CONTROL = '/[\x00-\x1f\x7f]|[\x{0080}-\x{009f}\x{2028}\x{2029}]/u';
    private const MAX_REFERENCES = 20;

    /**
     * @param string[] $to @param string[] $cc @param string[] $bcc @param string[] $replyTo @param string[] $references
     */
    private function __construct(
        public readonly array $to,
        public readonly array $cc,
        public readonly array $bcc,
        public readonly array $replyTo,
        public readonly ?string $fromName,
        public readonly ?string $inReplyTo,
        public readonly array $references,
        public readonly string $subject,
        public readonly ?string $text,
        public readonly ?string $html,
    ) {
    }

    /** The account id, checked first so that access is decided before the rest is looked at. */
    public static function account(array $params): string
    {
        $v = $params['account'] ?? null;
        return is_string($v) && preg_match(Config::ACCOUNT_RE, $v) === 1 ? $v : throw self::bad('account', 'must be an account id');
    }

    /** @param array<array-key,mixed> $params */
    public static function parse(array $params, int $maxRecipients, int $maxBytes): self
    {
        if (array_key_exists('from', $params)) {
            throw new ApiError(422, 'from_not_allowed', 'The sender cannot be chosen: mail is always sent from the account\'s own address. Remove "from".');
        }
        foreach (array_keys($params) as $k) {
            if (!in_array($k, self::FIELDS, true)) {
                throw new ApiError(422, 'unknown_field', 'Unknown field. Allowed: ' . implode(', ', self::FIELDS) . '.');
            }
        }
        $to = self::addresses($params, 'to', true);
        $cc = self::addresses($params, 'cc');
        $bcc = self::addresses($params, 'bcc');
        if (count($to) + count($cc) + count($bcc) > $maxRecipients) {
            throw new ApiError(422, 'too_many_recipients', "At most $maxRecipients recipients in to, cc and bcc together.");
        }
        $reply = self::addresses($params, 'reply_to');
        if (count($reply) > 5) {
            throw self::bad('reply_to', 'accepts at most 5 addresses');
        }
        $text = self::body($params, 'text');
        $html = self::body($params, 'html');
        if ($text === null && $html === null) {
            throw self::bad('text', 'or html is required');
        }
        if (strlen((string) $text) + strlen((string) $html) > $maxBytes) {
            throw new ApiError(413, 'too_large', "The message body exceeds the limit of $maxBytes bytes.");
        }
        return new self($to, $cc, $bcc, $reply, self::fromName($params), self::messageId($params, 'in_reply_to'),
            self::references($params), self::subject($params), $text, $html);
    }

    private static function bad(string $field, string $what): ApiError
    {
        return new ApiError(422, 'validation_failed', "Field $field $what.");
    }

    /** ASCII addresses only: no display names, quoting, comments, groups or IDN. */
    public static function address(mixed $v): bool
    {
        if (!is_string($v) || strlen($v) > 254 || filter_var($v, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }
        $at = strrpos($v, '@');
        return $at !== false
            && preg_match(self::LOCAL, substr($v, 0, $at)) === 1
            && !str_contains(substr($v, 0, $at), '..') && !str_starts_with($v, '.') && !str_contains($v, '.@')
            && preg_match(self::DOMAIN, substr($v, $at + 1)) === 1;
    }

    /** @return string[] */
    private static function addresses(array $p, string $name, bool $required = false): array
    {
        $v = $p[$name] ?? null;
        if ($v === null) {
            return $required ? throw self::bad($name, 'is required') : [];
        }
        $list = is_string($v) ? [$v] : $v;
        if (!is_array($list) || !array_is_list($list) || ($required && $list === [])) {
            throw self::bad($name, 'must be an email address or a non-empty array of them');
        }
        foreach ($list as $a) {
            if (!self::address($a)) {
                throw self::bad($name, 'holds an invalid email address (plain ASCII addresses only, no display names)');
            }
        }
        return $list;
    }

    private static function body(array $p, string $name): ?string
    {
        $v = $p[$name] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        if (!is_string($v)) {
            throw self::bad($name, 'must be a string');
        }
        if (preg_match('//u', $v) !== 1) {
            throw self::bad($name, 'must be valid UTF-8');
        }
        if (preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/', $v) === 1) {
            throw self::bad($name, 'must not contain control characters other than tab and line breaks');
        }
        return $v;
    }

    private static function line(array $p, string $name, int $max, bool $required = false): ?string
    {
        $v = $p[$name] ?? null;
        if ($v === null) {
            return $required ? throw self::bad($name, 'is required') : null;
        }
        if (!is_string($v) || ($required && trim($v) === '')) {
            throw self::bad($name, $required ? 'must be a non-empty string' : 'must be a string');
        }
        if (preg_match('//u', $v) !== 1) {
            throw self::bad($name, 'must be valid UTF-8');
        }
        if (preg_match(self::CONTROL, $v) === 1) {
            throw self::bad($name, 'must not contain line breaks or control characters');
        }
        if (strlen($v) > $max * 4 || preg_match_all('/./su', $v) > $max) {
            throw self::bad($name, "must be at most $max characters");
        }
        return $v;
    }

    private static function subject(array $p): string
    {
        return (string) self::line($p, 'subject', 250, true);
    }

    private static function fromName(array $p): ?string
    {
        $v = self::line($p, 'from_name', 100);
        return $v === null || trim($v) === '' ? null : trim($v);
    }

    private static function messageId(array $p, string $name): ?string
    {
        $v = $p[$name] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        return is_string($v) && preg_match(self::MSGID, $v) === 1 ? $v : throw self::bad($name, 'must be one Message-ID in angle brackets');
    }

    /** @return string[] */
    private static function references(array $p): array
    {
        $v = $p['references'] ?? null;
        if ($v === null || $v === '' || $v === []) {
            return [];
        }
        $list = is_string($v) ? preg_split('/ +/', trim($v)) : $v;
        if (!is_array($list) || !array_is_list($list) || count($list) > self::MAX_REFERENCES) {
            throw self::bad('references', 'must be Message-IDs in angle brackets, as a string or an array (at most ' . self::MAX_REFERENCES . ')');
        }
        foreach ($list as $id) {
            if (!is_string($id) || preg_match(self::MSGID, $id) !== 1) {
                throw self::bad('references', 'must be Message-IDs in angle brackets, as a string or an array (at most ' . self::MAX_REFERENCES . ')');
            }
        }
        return $list;
    }

    /** @return string[] unique envelope recipients, in the order to, cc, bcc */
    public function envelope(): array
    {
        $seen = [];
        foreach ([...$this->to, ...$this->cc, ...$this->bcc] as $a) {
            $seen[strtolower($a)] ??= $a;
        }
        return array_values($seen);
    }
}
