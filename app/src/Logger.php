<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Metadata-only JSON lines, one file per UTC day. Files past the retention period are deleted
 * when a new day's file is started.
 *
 *  api-YYYY-MM-DD.log      requests with a valid token. When it outgrows the size limit, the
 *                          newest two pieces are kept; the token rate limit bounds its growth.
 *  refused-YYYY-MM-DD.log  requests without a valid token or over the rate limit. It stops
 *                          growing at a fixed size, so strangers cannot push out the audit log.
 *
 * Callers must never pass bodies, secrets, search terms or raw paths.
 */
final class Logger
{
    /** Allowlist: any other field is dropped. */
    private const FIELDS = ['request_id', 'token', 'account', 'endpoint', 'status', 'ms', 'logins', 'reveal', 'batch', 'error', 'where', 'rcpts', 'message_id'];     // batch: number of UIDs in a batch move; rcpts, message_id: sends
    private const MAX_REFUSED = 262144;

    public function __construct(
        private readonly string $dir,
        private readonly int $maxBytes,
        private readonly int $days,
    ) {
    }

    public function write(array $entry, ?int $now = null): void
    {
        $now ??= time();
        $line = ['time' => gmdate('Y-m-d\TH:i:s\Z', $now)];
        foreach (self::FIELDS as $f) {
            if (isset($entry[$f])) {
                $line[$f] = is_int($entry[$f]) ? $entry[$f] : substr((string) $entry[$f], 0, 300);
            }
        }
        $refused = !isset($entry['token']) || ($entry['error'] ?? '') === 'rate_limited';
        $lock = @fopen($this->dir . '/log.lock', 'c');
        if ($lock === false) {
            return;
        }
        flock($lock, LOCK_EX);
        $log = $this->dir . ($refused ? '/refused-' : '/api-') . gmdate('Y-m-d', $now) . '.log';
        clearstatcache(true, $log);
        $size = is_file($log) ? (int) filesize($log) : -1;
        if ($size < 0) {
            $this->prune($now);
        } elseif (!$refused && $size >= $this->maxBytes) {
            @rename($log, substr($log, 0, -4) . '.1.log');
        }
        if (!$refused || $size < self::MAX_REFUSED) {
            @file_put_contents($log, json_encode($line, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE) . "\n", FILE_APPEND);
        }
        flock($lock, LOCK_UN);
        fclose($lock);
    }

    /** Keep today plus the previous ($days - 1) days. */
    public function prune(int $now): void
    {
        $oldest = gmdate('Y-m-d', $now - 86400 * ($this->days - 1));
        foreach (glob($this->dir . '/*.log') ?: [] as $f) {
            if (preg_match('/^(?:api|refused)-(\d{4}-\d\d-\d\d)(\.1)?\.log$/D', basename($f), $m) === 1 && $m[1] < $oldest) {
                @unlink($f);
            }
        }
        $fatal = $this->dir . '/php-error.log';
        if (is_file($fatal) && ((int) filemtime($fatal) < $now - 86400 * $this->days || filesize($fatal) > $this->maxBytes)) {
            @unlink($fatal);
        }
    }
}
