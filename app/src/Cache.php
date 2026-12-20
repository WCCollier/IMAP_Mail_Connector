<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Short-lived JSON cache. File names are hashes, so no client value reaches a path.
 * Entries can hold mail text: keep the directory private and the TTL short.
 */
final class Cache
{
    public function __construct(private readonly string $dir, private readonly int $ttl)
    {
    }

    /** @return array{at:int,data:array}|null */
    public function get(string $account, array $key, int $now): ?array
    {
        if ($this->ttl <= 0) {
            return null;
        }
        $raw = @file_get_contents($this->path($account, $key));
        $e = $raw === false ? null : json_decode($raw, true);
        return is_array($e) && is_int($e['at'] ?? null) && $e['at'] <= $now && $e['at'] + $this->ttl > $now ? $e : null;
    }

    public function put(string $account, array $key, array $data, int $now): void
    {
        if ($this->ttl <= 0) {
            return;
        }
        $path = $this->path($account, $key);
        if (!is_dir(dirname($path))) {
            @mkdir(dirname($path), 0700, true);
        }
        $json = json_encode(['at' => $now, 'data' => $data], JSON_INVALID_UTF8_SUBSTITUTE);
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if ($json !== false && @file_put_contents($tmp, $json) === strlen($json)) {
            @rename($tmp, $path);
        } else {
            @unlink($tmp);
        }
    }

    public function forget(string $account): void
    {
        foreach (glob($this->dir . '/' . hash('sha256', $account) . '/*') ?: [] as $f) {
            @unlink($f);
        }
    }

    /** Delete expired entries or, with $all, everything. */
    public function sweep(int $now, bool $all = false): void
    {
        foreach (glob($this->dir . '/*/*') ?: [] as $f) {
            if ($all || (int) @filemtime($f) + $this->ttl < $now) {
                @unlink($f);
            }
        }
    }

    private function path(string $account, array $key): string
    {
        return $this->dir . '/' . hash('sha256', $account) . '/' . hash('sha256', json_encode($key, JSON_THROW_ON_ERROR)) . '.json';
    }
}
