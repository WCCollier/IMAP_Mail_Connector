<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Tokens look like mapi_<12 hex id>_<64 hex secret>. The secret is 256 random bits, so a
 * plain SHA-256 is enough: slow hashes protect guessable passwords, and this is not guessable.
 */
final class Auth
{
    /** @param array<string,array> $tokens */
    public function __construct(private readonly array $tokens)
    {
    }

    /** @return array{id:string,token:string,hash:string} */
    public static function mint(?string $id = null): array
    {
        $id ??= bin2hex(random_bytes(6));
        $token = 'mapi_' . $id . '_' . bin2hex(random_bytes(32));
        return ['id' => $id, 'token' => $token, 'hash' => self::hash($token)];
    }

    public static function hash(#[\SensitiveParameter] string $token): string
    {
        return hash('sha256', $token);
    }

    public function authenticate(#[\SensitiveParameter] ?string $header, int $now): Client
    {
        $ok = preg_match('/^[Bb]earer +(mapi_([a-f0-9]{12})_[a-f0-9]{64})$/D', (string) $header, $m) === 1;
        $entry = $ok ? ($this->tokens[$m[2]] ?? null) : null;
        // Always do one comparison, so an unknown id costs the same as a wrong secret.
        $match = hash_equals($entry['hash'] ?? str_repeat('0', 64), self::hash($m[1] ?? ''));
        $expired = isset($entry['expires']) && $now >= (int) $entry['expires'];
        if (!$match || $entry === null || $expired) {
            throw new ApiError(401, 'unauthorized', 'Missing or invalid bearer token.');
        }
        return new Client($m[2], (string) ($entry['label'] ?? ''), $entry['accounts'], $entry['actions']);
    }
}
