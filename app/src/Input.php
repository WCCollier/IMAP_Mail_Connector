<?php
declare(strict_types=1);

namespace MailApi;

/** Strict parameter validation. Errors name the parameter and never repeat its value. */
final class Input
{
    /**
     * @param array<array-key,mixed> $params
     * @param string[] $allowed
     * @param string[] $arrays parameters that may be JSON arrays (checked by their own reader)
     */
    public function __construct(private readonly array $params, array $allowed, array $arrays = [])
    {
        foreach ($params as $k => $v) {
            if (!in_array((string) $k, $allowed, true)) {
                throw self::bad(in_array($k, ['from', 'subject', 'text'], true)
                    ? 'from, subject and text are accepted only by POST /v1/search (URLs end up in web server logs).'
                    : 'Unknown parameter. Allowed here: ' . (implode(', ', $allowed) ?: 'none') . '.');
            }
            if ((is_array($v) && !in_array((string) $k, $arrays, true)) || is_float($v)) {
                throw self::bad("Parameter $k has the wrong type.");
            }
        }
    }

    private static function bad(string $message): ApiError
    {
        return new ApiError(400, 'invalid_parameter', $message);
    }

    private function str(string $name): ?string
    {
        $v = $this->params[$name] ?? null;
        if ($v === null || $v === '') {
            return null;
        }
        return is_bool($v) ? ($v ? '1' : '0') : (string) $v;
    }

    public function account(): string
    {
        return self::checkAccount($this->str('account') ?? throw self::bad('Parameter account is required.'));
    }

    public static function checkAccount(string $v): string
    {
        return preg_match(Config::ACCOUNT_RE, $v) === 1 ? $v : throw self::bad('Invalid account id.');
    }

    /** @return string[]|null */
    public function accounts(): ?array
    {
        $v = $this->str('accounts');
        return $v === null ? null : array_values(array_unique(array_map(self::checkAccount(...), explode(',', $v))));
    }

    public function folder(string $name = 'folder', ?string $default = 'INBOX'): string
    {
        return self::checkFolder($this->str($name) ?? $default ?? throw self::bad("Parameter $name is required."), $name);
    }

    public static function checkFolder(string $v, string $name = 'folder'): string
    {
        $bad = strlen($v) > 255
            || preg_match('//u', $v) !== 1
            || preg_match('/[\x00-\x1f\x7f{}"\\\\*%]/', $v) === 1         // controls, quoting, LIST wildcards
            || preg_match('~^[#/\~.]|[/.]$|\.\.|//|\./|/\.~', $v) === 1   // namespaces, absolute paths, traversal
            || trim($v) !== $v;
        return $bad ? throw self::bad("Invalid $name name.") : $v;
    }

    /** Whether the client gave this parameter (null and "" count as not given, as everywhere else). */
    public function has(string $name): bool
    {
        $v = $this->params[$name] ?? null;
        return $v !== null && $v !== '';
    }

    /**
     * A JSON array of UIDs for batch writes. Strict: only a non-empty list of JSON integers
     * 1..4294967295 (no strings, floats or booleans), at most $max entries, and no duplicates.
     * Duplicates are refused rather than merged: they usually mean a bug in the client, and the
     * counts in the answer should match what was asked.
     * @return int[]
     */
    public function uidArray(string $name, int $max): array
    {
        $v = $this->params[$name] ?? null;
        if (!is_array($v) || $v === [] || !array_is_list($v)) {
            throw self::bad("Parameter $name must be a non-empty JSON array of UIDs.");
        }
        if (count($v) > $max) {
            throw self::bad("Parameter $name accepts at most $max UIDs.");
        }
        foreach ($v as $u) {
            if (!is_int($u) || $u < 1 || $u > 4294967295) {
                throw self::bad("Every entry of $name must be an integer from 1 to 4294967295.");
            }
        }
        if (count(array_unique($v)) !== count($v)) {
            throw self::bad("Parameter $name must not contain duplicate UIDs.");
        }
        return $v;
    }

    public function uint32(string $name, bool $required = false): ?int
    {
        $v = $this->str($name);
        if ($v === null) {
            return $required ? throw self::bad("Parameter $name is required.") : null;
        }
        if (preg_match('/^[1-9]\d{0,9}$/D', $v) !== 1 || (int) $v > 4294967295) {
            throw self::bad("Parameter $name must be a positive integer.");
        }
        return (int) $v;
    }

    /** @return int[] */
    public function uids(int $max): array
    {
        $v = $this->str('uid') ?? throw self::bad('Parameter uid is required.');
        if (strlen($v) > 1000 || preg_match('/^[1-9]\d{0,9}(,[1-9]\d{0,9})*$/D', $v) !== 1) {
            throw self::bad('Parameter uid must be one UID or a comma-separated list.');
        }
        $uids = array_values(array_unique(array_map('intval', explode(',', $v))));
        if (count($uids) > $max || max($uids) > 4294967295) {
            throw self::bad("Parameter uid accepts at most $max valid UIDs.");
        }
        return $uids;
    }

    public function limit(int $default, int $max): int
    {
        $v = $this->uint32('limit') ?? min($default, $max);
        return $v <= $max ? $v : throw self::bad("Parameter limit must be at most $max.");
    }

    public function bool(string $name): ?bool
    {
        return match ($this->str($name)) {
            null => null,
            '1', 'true' => true,
            '0', 'false' => false,
            default => throw self::bad("Parameter $name must be true or false."),
        };
    }

    /** @param string[] $allowed the first one is the default */
    public function choice(string $name, array $allowed): string
    {
        $v = $this->str($name) ?? $allowed[0];
        return in_array($v, $allowed, true) ? $v : throw self::bad("Parameter $name must be one of: " . implode(', ', $allowed) . '.');
    }

    /** Refuse, before any login, what could not be a password or could break the IMAP dialogue. */
    public static function checkPassword(#[\SensitiveParameter] mixed $v): string
    {
        if (!is_string($v) || $v === '' || strlen($v) > 256 || preg_match('/[\x00-\x1f\x7f]/', $v) === 1) {
            throw self::bad('The mailbox password is empty, too long or contains control characters.');
        }
        return $v;
    }

    /** @return string|null YYYY-MM-DD */
    public function date(string $name): ?string
    {
        $v = $this->str($name);
        if ($v === null) {
            return null;
        }
        if (preg_match('/^((?:19|20)\d\d)-(\d\d)-(\d\d)$/D', $v, $m) !== 1 || !checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            throw self::bad("Parameter $name must be a date like 2026-01-31.");
        }
        return $v;
    }

    public function search(string $name): ?string
    {
        $v = $this->str($name);
        return $v === null ? null : self::checkSearch($v, $name);
    }

    /** Reject rather than escape: c-client's criteria parser has no escape for a double quote. */
    public static function checkSearch(string $v, string $name): string
    {
        if (preg_match('//u', $v) !== 1 || strlen($v) > 200 || preg_match('/[\x00-\x1f\x7f"\\\\]/', $v) === 1) {
            throw self::bad("Parameter $name must be at most 200 bytes without double quotes, backslashes or control characters.");
        }
        return $v;
    }

    public function part(): string
    {
        $v = $this->str('part') ?? throw self::bad('Parameter part is required.');
        return preg_match('/^[1-9]\d{0,2}(\.[1-9]\d{0,2}){0,9}$/D', $v) === 1 ? $v : throw self::bad('Invalid part number.');
    }

    /** Build an imap_search() criteria string; every value is checked again here. */
    public static function criteria(?string $since, bool $unseen, ?string $from = null, ?string $subject = null, ?string $text = null): string
    {
        $c = [];
        if ($unseen) {
            $c[] = 'UNSEEN';
        }
        if ($since !== null) {
            $c[] = 'SINCE "' . (new \DateTimeImmutable($since))->format('d-M-Y') . '"';
        }
        foreach (['FROM' => $from, 'SUBJECT' => $subject, 'TEXT' => $text] as $k => $v) {
            if ($v !== null) {
                $c[] = $k . ' "' . self::checkSearch($v, strtolower($k)) . '"';
            }
        }
        return $c === [] ? 'ALL' : implode(' ', $c);
    }
}
