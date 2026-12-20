<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Sliding-window counters in one JSON file. Reads and writes hold an exclusive flock on
 * a separate lock file; data is replaced by rename, so a crash cannot leave half a file.
 * Any storage problem throws, so limits fail closed.
 */
final class WindowStore
{
    private const MAX_KEYS = 2000;

    public function __construct(private readonly string $file)
    {
    }

    /**
     * Check every rule; record one event on each only if all of them allow it.
     * @param list<array{0:string,1:int,2:int}> $rules [key, limit, window seconds]
     * @return array{key:string,retry_after:int}|null null when allowed
     */
    public function hit(array $rules, int $now): ?array
    {
        return $this->locked(static function (array &$data) use ($rules, $now): ?array {
            $blocked = self::firstBlocked($data, $rules, $now);
            if ($blocked === null) {
                foreach ($rules as [$key, , $window]) {
                    $data[$key] = ['w' => $window, 't' => [...self::live($data[$key] ?? null, $window, $now), $now]];
                }
            }
            return $blocked;
        }, $now);
    }

    /** Same test as hit(), without recording. */
    public function peek(array $rules, int $now): ?array
    {
        return $this->locked(static fn (array &$data): ?array => self::firstBlocked($data, $rules, $now), $now);
    }

    public function count(string $key, int $window, int $now): int
    {
        return $this->locked(static fn (array &$data): int => count(self::live($data[$key] ?? null, $window, $now)), $now);
    }

    /** Remember only the latest time for a key, for $window seconds. */
    public function touch(string $key, int $window, int $now): void
    {
        $this->locked(static function (array &$data) use ($key, $window, $now): void {
            $data[$key] = ['w' => $window, 't' => [$now]];
        }, $now);
    }

    /** @return array<string,int> latest time of every key */
    public function latest(int $now): array
    {
        return $this->locked(static fn (array &$data): array => array_map(static fn (array $e): int => max($e['t']), $data), $now);
    }

    public function reset(string $key, int $now): void
    {
        $this->locked(static function (array &$data) use ($key): void {
            unset($data[$key]);
        }, $now);
    }

    private static function firstBlocked(array $data, array $rules, int $now): ?array
    {
        foreach ($rules as [$key, $limit, $window]) {
            $live = self::live($data[$key] ?? null, $window, $now);
            if (count($live) >= $limit) {
                $frees = $live[count($live) - $limit] + $window;
                return ['key' => $key, 'retry_after' => max(1, $frees - $now)];
            }
        }
        return null;
    }

    /** @return int[] */
    private static function live(?array $entry, int $window, int $now): array
    {
        return array_values(array_filter($entry['t'] ?? [], static fn (int $t): bool => $t > $now - $window));
    }

    private function locked(callable $fn, int $now): mixed
    {
        $lock = @fopen($this->file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('state not writable');
        }
        try {
            $raw = is_file($this->file) ? file_get_contents($this->file) : '{}';
            $before = json_decode((string) $raw, true);
            if (!is_array($before)) {
                throw new \RuntimeException('state file corrupt');
            }
            $data = $before;
            $result = $fn($data);
            if ($data !== $before) {
                $this->save($data, $now);
            }
            return $result;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function save(array $data, int $now): void
    {
        $data = array_filter($data, static fn (array $e): bool => self::live($e, $e['w'], $now) !== []);
        if (count($data) > self::MAX_KEYS) {
            uasort($data, static fn (array $a, array $b): int => max($b['t']) <=> max($a['t']));
            $data = array_slice($data, 0, self::MAX_KEYS, true);
        }
        $json = json_encode((object) $data, JSON_THROW_ON_ERROR);
        $tmp = $this->file . '.tmp';
        if (@file_put_contents($tmp, $json) !== strlen($json) || !rename($tmp, $this->file)) {
            throw new \RuntimeException('state not writable');
        }
    }
}
