<?php
declare(strict_types=1);

namespace MailApi;

/**
 * config.php returns ['settings' => overrides, 'accounts' => ..., 'tokens' => ...].
 * Any setting missing from the file takes its value from DEFAULTS.
 */
final class Config
{
    public const DEFAULTS = [
        'imap_server' => '{localhost:993/imap/ssl/novalidate-cert}',
        'imap_open_timeout' => 10,
        'imap_read_timeout' => 20,
        'read_only_mode' => false,      // emergency switch: true refuses every write, whatever the token scopes
        'move_denied_folders' => ['trash', 'deleted', 'deleted items', 'deleted messages', 'junk', 'junk email', 'junk e-mail', 'spam', 'bulk mail',
            'bin', 'papierkorb', 'gelöschte elemente', 'gelöschte objekte', 'spamverdacht', 'corbeille', 'éléments supprimés', 'indésirables',
            'courrier indésirable', 'papelera', 'elementos eliminados', 'correo no deseado', 'cestino', 'posta eliminata', 'posta indesiderata',
            'lixeira', 'itens excluídos', 'lixo eletrônico', 'prullenbak', 'verwijderde items', 'ongewenste e-mail'],
        'max_logins_per_account_hour' => 12,
        'max_logins_per_token_hour' => 16,
        'max_logins_total_hour' => 24,
        'max_auth_failures_hour' => 3,
        'rate_per_minute' => 20,
        'rate_per_hour' => 200,
        'auth_failures_per_ip_15min' => 20,
        'cache_ttl' => 120,
        'list_limit_default' => 25,
        'list_limit_max' => 100,
        'digest_limit_default' => 10,
        'digest_limit_max' => 25,
        'digest_since_days' => 2,
        'digest_time_budget' => 40,
        'max_uids_per_read' => 10,
        'max_uids_per_move' => 200,     // UIDs in one batch POST /v1/message/move
        'max_text_bytes' => 2097152,
        'max_html_seconds' => 3,
        'max_read_seconds' => 25,
        'max_body_chars' => 60000,
        'max_attachment_bytes' => 26214400,
        'max_raw_bytes' => 5242880,
        'body_preference' => 'html',
        'trusted_proxies' => [],
        'log_days' => 14,
        'log_max_bytes' => 3145728,
        // Sending (POST /v1/message/send). SMTP is always implicit TLS (ssl://, normally port 465).
        'smtp_host' => 'localhost',     // like imap_server: the real value for HostGator is the mail host, e.g. mail.example.com
        'smtp_port' => 465,
        'smtp_timeout' => 15,           // seconds for connecting, and for each reply
        'smtp_tls_verify' => false,     // only honoured for localhost/127.0.0.1; any other host is always verified
        'smtp_helo_name' => '',         // EHLO name; empty means the domain of the From address
        'max_recipients' => 10,         // to + cc + bcc in one message
        'max_send_bytes' => 262144,     // text + html (each as sent), and the finished message
        'max_sends_per_account_hour' => 20,
        'max_sends_per_token_hour' => 20,
        'max_send_auth_failures_hour' => 3,     // SMTP password rejections per mailbox before sending pauses
    ];

    /** Integer settings: [min, max]. 29 keeps both login counters under HostGator's 30. */
    public const RANGES = [
        'imap_open_timeout' => [1, 30],
        'imap_read_timeout' => [1, 50],
        'max_logins_per_account_hour' => [1, 29],
        'max_logins_per_token_hour' => [1, 29],
        'max_logins_total_hour' => [1, 29],
        'max_auth_failures_hour' => [1, 10],
        'rate_per_minute' => [1, 600],
        'rate_per_hour' => [1, 10000],
        'auth_failures_per_ip_15min' => [1, 1000],
        'cache_ttl' => [0, 900],
        'list_limit_default' => [1, 200],
        'list_limit_max' => [1, 200],
        'digest_limit_default' => [1, 100],
        'digest_limit_max' => [1, 100],
        'digest_since_days' => [0, 30],
        'digest_time_budget' => [5, 50],
        'max_uids_per_read' => [1, 25],
        'max_uids_per_move' => [1, 500],
        'max_text_bytes' => [1024, 10485760],
        'max_html_seconds' => [1, 10],
        'max_read_seconds' => [5, 45],
        'max_body_chars' => [500, 500000],
        'max_attachment_bytes' => [1024, 104857600],
        'max_raw_bytes' => [1024, 20971520],
        'log_days' => [1, 365],
        'log_max_bytes' => [10240, 104857600],
        'smtp_port' => [1, 65535],
        'smtp_timeout' => [3, 30],
        'max_recipients' => [1, 50],
        'max_send_bytes' => [1024, 1048576],
        'max_sends_per_account_hour' => [1, 100],
        'max_sends_per_token_hour' => [1, 100],
        'max_send_auth_failures_hour' => [1, 10],
    ];

    /** Plain-text and STARTTLS ports: SMTP here is implicit TLS only, so these can never work. */
    public const SMTP_REFUSED_PORTS = [25, 587];
    public const HOST_RE = '/^(?=.{1,253}$)[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*$/D';

    public const SERVER_RE = '~^\{[A-Za-z0-9.-]+:\d{1,5}(/[a-z0-9-]+)+\}$~D';
    public const ACCOUNT_RE = '/^[a-z0-9](?:[a-z0-9_-]|\.(?!\.)){0,62}$/D';

    /** @param array<string,mixed> $settings @param array<string,array> $accounts @param array<string,array> $tokens */
    private function __construct(
        private readonly array $settings,
        public readonly array $accounts,
        public readonly array $tokens,
    ) {
    }

    public static function load(string $file): self
    {
        return self::fromArray(self::read($file));
    }

    private static function read(string $file): mixed
    {
        clearstatcache(true, $file);
        if (!is_file($file)) {
            throw new \RuntimeException('config file missing');
        }
        if ((fileperms($file) & 0077) !== 0) {
            throw new \RuntimeException('config file must be mode 600');
        }
        // Make revocations immediate even if opcache does not check timestamps.
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($file, true);
        }
        return (static fn () => require $file)();
    }

    public static function fromArray(mixed $data): self
    {
        if (!is_array($data)) {
            throw new \RuntimeException('config must return an array');
        }
        $settings = $data['settings'] ?? [];
        foreach ($settings as $k => $v) {
            self::checkSetting((string) $k, $v);
        }
        foreach ($data['accounts'] ?? [] as $id => $a) {
            $mode = $a['credentials'] ?? 'stored';
            $max = $a['max_logins_hour'] ?? 1;
            if (preg_match(self::ACCOUNT_RE, (string) $id) !== 1
                || !is_string($a['username'] ?? null)
                || !in_array($mode, ['stored', 'client'], true)
                || ($mode === 'stored' && !is_string($a['password'] ?? null))
                || ($mode === 'client' && isset($a['password']))        // a forgotten copy must not linger
                || !is_bool($a['redact'] ?? true)
                || !is_int($max) || $max < 1 || $max > self::RANGES['max_logins_per_account_hour'][1]
                || (isset($a['server']) && !self::validServer($a['server']))
                || (isset($a['smtp_host']) && !self::validHost($a['smtp_host']))
                || (isset($a['smtp_port']) && !self::validSmtpPort($a['smtp_port']))) {
                throw new \RuntimeException('invalid account entry in config');
            }
        }
        foreach ($data['tokens'] ?? [] as $id => $t) {
            if (preg_match('/^[a-f0-9]{12}$/D', (string) $id) !== 1
                || preg_match('/^[a-f0-9]{64}$/D', (string) ($t['hash'] ?? '')) !== 1
                || !is_array($t['accounts'] ?? null) || !is_array($t['actions'] ?? null)
                || array_diff($t['actions'], Scopes::grantable()) !== []
                || !is_int($t['max_logins_hour'] ?? 1) || ($t['max_logins_hour'] ?? 1) < 1 || ($t['max_logins_hour'] ?? 1) > 29) {
                throw new \RuntimeException('invalid token entry in config');
            }
        }
        return new self($settings + self::DEFAULTS, $data['accounts'] ?? [], $data['tokens'] ?? []);
    }

    /** Off this machine, require TLS with a checked certificate. */
    private static function validServer(mixed $v): bool
    {
        if (!is_string($v) || preg_match(self::SERVER_RE, $v) !== 1) {
            return false;
        }
        if (preg_match('/^\{(localhost|127\.0\.0\.1):/i', $v) === 1) {
            return true;
        }
        return preg_match('~/(ssl|tls)[/}]~', $v) === 1 && preg_match('~/(novalidate-cert|notls)[/}]~', $v) !== 1;
    }

    public static function validHost(mixed $v): bool
    {
        return is_string($v) && preg_match(self::HOST_RE, $v) === 1;
    }

    private static function validSmtpPort(mixed $v): bool
    {
        return is_int($v) && $v >= self::RANGES['smtp_port'][0] && $v <= self::RANGES['smtp_port'][1] && !in_array($v, self::SMTP_REFUSED_PORTS, true);
    }

    public static function isLoopback(string $host): bool
    {
        return in_array(strtolower($host), ['localhost', '127.0.0.1'], true);
    }

    public static function checkSetting(string $key, mixed $v): void
    {
        if (!array_key_exists($key, self::DEFAULTS)) {
            throw new \InvalidArgumentException('unknown setting name');
        }
        $ok = match (true) {
            $key === 'smtp_port' => self::validSmtpPort($v),
            isset(self::RANGES[$key]) => is_int($v) && $v >= self::RANGES[$key][0] && $v <= self::RANGES[$key][1],
            $key === 'read_only_mode', $key === 'smtp_tls_verify' => is_bool($v),
            $key === 'smtp_host' => self::validHost($v),
            $key === 'smtp_helo_name' => $v === '' || self::validHost($v),
            $key === 'imap_server' => self::validServer($v),
            $key === 'body_preference' => in_array($v, ['html', 'plain'], true),
            default => is_array($v) && array_filter($v, static fn ($x) => !is_string($x)) === [],
        };
        if (!$ok) {
            throw new \InvalidArgumentException('invalid value for setting ' . $key);
        }
    }

    public function get(string $key): mixed
    {
        return $this->settings[$key];
    }

    /** True when the bot supplies the mailbox password with each request. */
    public function clientMode(string $account): bool
    {
        return ($this->accounts[$account]['credentials'] ?? 'stored') === 'client';
    }

    /** Redaction is on unless the account turns it off. */
    public function redacts(string $account): bool
    {
        return (bool) ($this->accounts[$account]['redact'] ?? true);
    }

    public function maxLogins(string $account): int
    {
        return $this->accounts[$account]['max_logins_hour'] ?? $this->settings['max_logins_per_account_hour'];
    }

    public function maxTokenLogins(string $token): int
    {
        return $this->tokens[$token]['max_logins_hour'] ?? $this->settings['max_logins_per_token_hour'];
    }

    /**
     * Connection settings for sending as this account. TLS is always on. The certificate is always
     * checked, except for localhost/127.0.0.1 where smtp_tls_verify (default false, like the IMAP
     * default novalidate-cert) decides: a certificate cannot match "localhost".
     * @return array{host:string,port:int,timeout:int,verify:bool,helo:string}
     */
    public function smtp(string $account): array
    {
        $host = $this->accounts[$account]['smtp_host'] ?? $this->settings['smtp_host'];
        return [
            'host' => $host,
            'port' => $this->accounts[$account]['smtp_port'] ?? $this->settings['smtp_port'],
            'timeout' => $this->settings['smtp_timeout'],
            'verify' => !self::isLoopback($host) || $this->settings['smtp_tls_verify'],
            'helo' => $this->settings['smtp_helo_name'],
        ];
    }

    /**
     * Read, change and atomically replace the file under a lock.
     * @param callable(array):array $change
     */
    public static function update(string $file, callable $change): void
    {
        $lock = fopen($file . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('cannot lock config');
        }
        try {
            $data = is_file($file) ? self::read($file) : [];
            $data = $change($data + ['settings' => [], 'accounts' => [], 'tokens' => []]);
            self::fromArray($data);
            $php = "<?php\n// Managed by bin/mailapi-admin.php, which rewrites this file (added comments are lost).\n"
                . "// Contains mailbox passwords. Keep mode 600 and outside the web root.\nreturn "
                . var_export($data, true) . ";\n";
            $tmp = $file . '.' . bin2hex(random_bytes(6)) . '.tmp';
            $h = fopen($tmp, 'x');
            if ($h === false) {
                throw new \RuntimeException('cannot write config');
            }
            chmod($tmp, 0600);
            $ok = fwrite($h, $php) === strlen($php) && fflush($h);
            fclose($h);
            if (!$ok || !rename($tmp, $file)) {
                @unlink($tmp);
                throw new \RuntimeException('cannot write config');
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
