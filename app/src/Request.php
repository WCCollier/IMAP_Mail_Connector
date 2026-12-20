<?php
declare(strict_types=1);

namespace MailApi;

final class Request
{
    public const MAX_BODY = 16384;
    /** Largest body read for POST /v1/message/send: max_send_bytes (at most 1 MiB) as JSON, which can double or triple it. */
    public const MAX_SEND_BODY = 3 * 1048576 + 16384;
    public const SEND_PATH = '/v1/message/send';
    private const PASSWORD_KEY = '/^(REDIRECT_)*HTTP_X_MAILBOX_PASSWORD/';

    /** @var array<string,mixed> server variables without the mailbox password */
    public readonly array $server;
    private ?\SensitiveParameterValue $password = null;

    /** @param array<array-key,mixed> $query @param array<string,mixed> $server */
    public function __construct(
        public readonly string $method,
        public readonly string $path,
        public readonly array $query = [],
        #[\SensitiveParameter] public readonly string $body = '',
        #[\SensitiveParameter] array $server = [],
    ) {
        foreach ($server as $k => $v) {
            if (preg_match(self::PASSWORD_KEY, (string) $k) === 1) {
                if (str_ends_with((string) $k, 'HTTP_X_MAILBOX_PASSWORD') && is_string($v) && $v !== '') {
                    $this->password ??= new \SensitiveParameterValue($v);
                }
                unset($server[$k]);
            }
        }
        $this->server = $server;
    }

    public static function fromGlobals(): self
    {
        $path = (string) parse_url((string) ($_SERVER['REQUEST_URI'] ?? '/'), PHP_URL_PATH);
        $script = (string) ($_SERVER['SCRIPT_NAME'] ?? '');
        $base = rtrim(str_replace('\\', '/', dirname($script)), '/');
        // Accept both /mailapi/v1/... (rewritten) and /mailapi/index.php/v1/... (no rewriting).
        if ($script !== '' && ($path === $script || str_starts_with($path, $script . '/'))) {
            $path = substr($path, strlen($script));
        } elseif ($base !== '' && str_starts_with($path, $base . '/')) {
            $path = substr($path, strlen($base));
        }
        $body = '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') === 'POST') {
            $max = '/' . trim($path, '/') === self::SEND_PATH ? self::MAX_SEND_BODY : self::MAX_BODY;
            $body = (string) file_get_contents('php://input', false, null, 0, $max + 1);
        }
        $request = new self((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'), '/' . trim($path, '/'), $_GET, $body, $_SERVER);
        self::scrubGlobals();
        return $request;
    }

    /**
     * Remove credentials from every place ordinary PHP code (or a dump of it) could read them.
     * The web server's own copy, getallheaders() and php://input are out of PHP's reach.
     */
    private static function scrubGlobals(): void
    {
        foreach (array_keys($_SERVER + $_ENV + getenv()) as $k) {
            $k = (string) $k;
            if (preg_match(self::PASSWORD_KEY, $k) === 1 || str_ends_with($k, 'HTTP_AUTHORIZATION')) {
                unset($_SERVER[$k], $_ENV[$k]);
                @putenv($k);
            }
        }
    }

    /** Returns the X-Mailbox-Password header once; later calls return null. */
    public function takePassword(): ?string
    {
        $v = $this->password?->getValue();
        $this->password = null;
        return $v;
    }

    /**
     * Trust only values the web server itself sets. SERVER_PORT is ignored because Apache can
     * derive it from the client's Host header. X-Forwarded-Proto counts only when the direct
     * peer is a configured proxy.
     * @param string[] $trustedProxies
     */
    public function isHttps(array $trustedProxies): bool
    {
        $https = strtolower((string) ($this->server['HTTPS'] ?? ''));
        if ($https === 'on' || $https === '1' || strtolower((string) ($this->server['REQUEST_SCHEME'] ?? '')) === 'https') {
            return true;
        }
        return in_array($this->server['REMOTE_ADDR'] ?? '', $trustedProxies, true)
            && strtolower(trim((string) ($this->server['HTTP_X_FORWARDED_PROTO'] ?? ''))) === 'https';
    }

    public function authorization(): ?string
    {
        foreach (['HTTP_AUTHORIZATION', 'REDIRECT_HTTP_AUTHORIZATION', 'REDIRECT_REDIRECT_HTTP_AUTHORIZATION'] as $k) {
            if (is_string($this->server[$k] ?? null) && $this->server[$k] !== '') {
                return trim($this->server[$k]);
            }
        }
        return null;
    }

    /** @return array<array-key,mixed> */
    public function json(int $max = self::MAX_BODY): array
    {
        if (strlen($this->body) > $max) {
            throw new ApiError(413, 'too_large', 'Request body is too large.');
        }
        if (preg_match('~^application/json\s*(;|$)~i', (string) ($this->server['CONTENT_TYPE'] ?? '')) !== 1) {
            throw new ApiError(415, 'unsupported_media_type', 'Send the body as application/json.');
        }
        $v = json_decode($this->body, true, 4);
        return is_array($v) ? $v : throw new ApiError(400, 'invalid_json', 'The body must be a JSON object.');
    }
}
