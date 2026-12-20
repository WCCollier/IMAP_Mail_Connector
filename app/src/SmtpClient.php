<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Minimal SMTP submission client over implicit TLS (ssl://, normally port 465). There is no plain-text
 * and no STARTTLS mode, so credentials never travel unencrypted. No reply text from the server is ever
 * put into an error message (banners can name hosts or software); errors carry only a fixed message.
 *
 * Error mapping:
 *   502 smtp_connect_failed | smtp_tls_failed | smtp_auth_unsupported | smtp_auth_failed
 *       smtp_protocol_error | smtp_temporary_failure | smtp_data_rejected | smtp_timeout
 *   422 smtp_sender_rejected | smtp_recipient_rejected | smtp_message_too_large   (the server said 5xx)
 */
final class SmtpClient implements Outbound
{
    /** @var resource|null */
    private $sock = null;
    private float $deadline = 0.0;
    private int $timeout = 15;

    public function send(array $conn, string $username, #[\SensitiveParameter] string $password, string $from, array $recipients, string $message, float $deadline): void
    {
        $this->deadline = $deadline;
        $this->timeout = $conn['timeout'];
        try {
            $this->open($conn);
            $this->dialogue($conn, $username, $password, $from, $recipients, $message);
        } finally {
            $this->close();
        }
    }

    private function open(array $conn): void
    {
        $ctx = stream_context_create(['ssl' => [
            'verify_peer' => $conn['verify'],
            'verify_peer_name' => $conn['verify'],
            'allow_self_signed' => !$conn['verify'],
            'peer_name' => $conn['host'],
            'SNI_enabled' => true,
            'SNI_server_name' => $conn['host'],
            'disable_compression' => true,
            'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
        ]]);
        $wait = max(1.0, min((float) $this->timeout, $this->deadline - microtime(true)));
        $sock = @stream_socket_client('ssl://' . $conn['host'] . ':' . $conn['port'], $errno, $errstr, $wait, STREAM_CLIENT_CONNECT, $ctx);
        if ($sock === false) {
            // The message may name hosts or certificates: use it only to tell TLS trouble from the rest.
            // PHP reports a failed handshake as errno 0 (the TCP connection itself worked).
            $tls = $errno === 0 || stripos((string) $errstr, 'ssl') !== false || stripos((string) $errstr, 'crypto') !== false || stripos((string) $errstr, 'certificate') !== false;
            throw $tls
                ? new ApiError(502, 'smtp_tls_failed', 'The TLS connection to the mail server could not be established or verified.')
                : new ApiError(502, 'smtp_connect_failed', 'Could not connect to the mail server.');
        }
        $this->sock = $sock;
        stream_set_blocking($sock, true);
    }

    private function close(): void
    {
        if (is_resource($this->sock)) {
            @fclose($this->sock);
        }
        $this->sock = null;
    }

    private function dialogue(array $conn, string $username, #[\SensitiveParameter] string $password, string $from, array $recipients, string $message): void
    {
        [$code] = $this->reply();
        if ($code !== 220) {
            throw self::protocol();
        }
        $helo = $conn['helo'] !== '' ? $conn['helo'] : substr($from, (int) strrpos($from, '@') + 1);
        [$code, $lines] = $this->command('EHLO ' . $helo);
        if ($code !== 250) {
            throw self::protocol();
        }
        $caps = self::capabilities($lines);
        if (isset($caps['SIZE']) && ctype_digit($caps['SIZE']) && (int) $caps['SIZE'] > 0 && strlen($message) > (int) $caps['SIZE']) {
            throw new ApiError(422, 'smtp_message_too_large', 'The mail server does not accept a message this large.');
        }
        $this->authenticate($caps['AUTH'] ?? '', $username, $password);

        [$code] = $this->command("MAIL FROM:<$from>");
        self::expect($code, 250, 'smtp_sender_rejected', 'The mail server rejected the sender address.');
        $rejected = 0;
        $temporary = false;
        foreach ($recipients as $rcpt) {
            [$code] = $this->command("RCPT TO:<$rcpt>");
            if ($code === 250 || $code === 251) {
                continue;
            }
            if ($code >= 500) {
                $rejected++;
            } else {
                $temporary = true;
            }
        }
        if ($rejected > 0) {
            $this->quit();
            throw new ApiError(422, 'smtp_recipient_rejected', "The mail server rejected $rejected recipient address" . ($rejected > 1 ? 'es' : '') . '. Nothing was sent.');
        }
        if ($temporary) {
            $this->quit();
            throw new ApiError(502, 'smtp_temporary_failure', 'The mail server could not accept a recipient right now. Nothing was sent.');
        }
        [$code] = $this->command('DATA');
        if ($code !== 354) {
            throw $code >= 500 ? new ApiError(502, 'smtp_data_rejected', 'The mail server refused the message.') : self::protocol();
        }
        $this->write(self::dotStuff($message) . ".\r\n");
        [$code] = $this->reply();
        if ($code >= 500) {
            throw new ApiError(502, 'smtp_data_rejected', 'The mail server refused the message.');
        }
        if ($code >= 400) {
            throw new ApiError(502, 'smtp_temporary_failure', 'The mail server could not accept the message right now.');
        }
        if ($code !== 250) {
            throw self::protocol();
        }
        $this->quit();
    }

    /**
     * Prefer PLAIN, then LOGIN, among what the server advertises. 504 (mechanism not available) moves on
     * to the next one; a rejected password stops at once, so one bad password costs one failure.
     */
    private function authenticate(string $advertised, string $user, #[\SensitiveParameter] string $pass): void
    {
        $offered = array_map('strtoupper', preg_split('/\s+/', trim($advertised), -1, PREG_SPLIT_NO_EMPTY) ?: []);
        $order = array_values(array_filter(['PLAIN', 'LOGIN'], static fn (string $m): bool => in_array($m, $offered, true)));
        if ($order === []) {
            throw new ApiError(502, 'smtp_auth_unsupported', 'The mail server offers no supported login method (PLAIN or LOGIN).');
        }
        foreach ($order as $mechanism) {
            $code = $mechanism === 'PLAIN'
                ? $this->command('AUTH PLAIN ' . base64_encode("\0" . $user . "\0" . $pass))[0]
                : $this->authLogin($user, $pass);
            if ($code === 235) {
                return;
            }
            if ($code === 504 || $code === 502) {
                continue;
            }
            throw match (true) {
                $code >= 500 || $code === 334 => new ApiError(502, 'smtp_auth_failed', 'The mail server did not accept the mailbox login.'),
                $code >= 400 => new ApiError(502, 'smtp_temporary_failure', 'The mail server could not check the login right now.'),
                default => self::protocol(),
            };
        }
        throw new ApiError(502, 'smtp_auth_unsupported', 'The mail server offers no supported login method (PLAIN or LOGIN).');
    }

    private function authLogin(string $user, #[\SensitiveParameter] string $pass): int
    {
        [$code] = $this->command('AUTH LOGIN');
        if ($code !== 334) {
            return $code;
        }
        [$code] = $this->command(base64_encode($user));
        if ($code !== 334) {
            return $code;
        }
        return $this->command(base64_encode($pass))[0];
    }

    private static function expect(int $code, int $want, string $error, string $message): void
    {
        if ($code === $want) {
            return;
        }
        throw $code >= 500 ? new ApiError(422, $error, $message) : ($code >= 400 ? new ApiError(502, 'smtp_temporary_failure', 'The mail server could not accept the message right now.') : self::protocol());
    }

    private static function protocol(): ApiError
    {
        return new ApiError(502, 'smtp_protocol_error', 'The mail server gave an unexpected answer.');
    }

    /** @param string[] $lines text after the code of each EHLO reply line, the first being the greeting @return array<string,string> */
    public static function capabilities(array $lines): array
    {
        $caps = [];
        foreach (array_slice($lines, 1) as $line) {
            [$k, $v] = explode(' ', $line . ' ', 2) + [1 => ''];
            $k = strtoupper(ltrim($k));
            if (str_starts_with($k, 'AUTH=')) {         // legacy form some servers still send
                $caps['AUTH'] = trim(($caps['AUTH'] ?? '') . ' ' . substr($k, 5) . ' ' . $v);
            } elseif ($k === 'AUTH') {
                $caps['AUTH'] = trim(($caps['AUTH'] ?? '') . ' ' . $v);
            } elseif ($k !== '') {
                $caps[$k] = trim($v);
            }
        }
        return $caps;
    }

    /** Normalise line endings to CRLF and double a dot at the start of any line (RFC 5321 4.5.2). Ends with CRLF. */
    public static function dotStuff(string $message): string
    {
        $m = (string) preg_replace('/\r\n|\r|\n/', "\r\n", $message);
        if (!str_ends_with($m, "\r\n")) {
            $m .= "\r\n";
        }
        $m = str_replace("\r\n.", "\r\n..", $m);
        return str_starts_with($m, '.') ? '.' . $m : $m;
    }

    private function quit(): void
    {
        try {
            $this->deadline = max($this->deadline, microtime(true) + 1);
            $this->command('QUIT');
        } catch (\Throwable) {
            // the message is already decided; a rude goodbye changes nothing
        }
    }

    /** @return array{0:int,1:string[]} */
    private function command(string $line): array
    {
        if (preg_match('/[\x00\r\n]/', $line) === 1) {
            throw new \LogicException('control character in SMTP command');
        }
        $this->write($line . "\r\n");
        return $this->reply();
    }

    private function write(string $data): void
    {
        $sock = $this->sock;
        for ($off = 0, $n = strlen($data); $off < $n;) {
            $w = is_resource($sock) ? @fwrite($sock, substr($data, $off, 16384)) : false;
            if ($w === false || $w === 0) {
                throw $this->timedOut() ? new ApiError(502, 'smtp_timeout', 'The mail server did not answer in time.') : self::protocol();
            }
            $off += $w;
        }
    }

    private function timedOut(): bool
    {
        return is_resource($this->sock) && (stream_get_meta_data($this->sock)['timed_out'] ?? false);
    }

    /**
     * One reply, multi-line aware ("250-..." continues, "250 ..." ends).
     * @return array{0:int,1:string[]}
     */
    private function reply(): array
    {
        $code = null;
        $lines = [];
        for ($i = 0; $i < 200; $i++) {
            $left = $this->deadline - microtime(true);
            if ($left <= 0) {
                throw new ApiError(502, 'smtp_timeout', 'The mail server did not answer in time.');
            }
            $wait = max(1, (int) ceil(min((float) $this->timeout, $left)));
            stream_set_timeout($this->sock, $wait);
            $raw = is_resource($this->sock) ? fgets($this->sock, 2048) : false;
            if ($raw === false) {
                throw $this->timedOut() ? new ApiError(502, 'smtp_timeout', 'The mail server did not answer in time.') : self::protocol();
            }
            if (preg_match('/^(\d{3})([ -])(.*?)\r?\n?$/Ds', $raw, $m) !== 1 || ($code !== null && (int) $m[1] !== $code)) {
                throw self::protocol();
            }
            $code = (int) $m[1];
            $lines[] = $m[3];
            if ($m[2] === ' ') {
                return [$code, $lines];
            }
        }
        throw self::protocol();
    }
}
