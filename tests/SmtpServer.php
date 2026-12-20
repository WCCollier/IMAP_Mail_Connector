<?php
declare(strict_types=1);

/** Starts tests/smtp_server.php (TLS with a throw-away self-signed certificate) and reads back its transcript. */
final class SmtpServer
{
    public int $port = 0;
    /** @var resource */
    private $proc;
    private string $transcript;
    private static ?string $pem = null;

    /** @param array<string,mixed> $scenario see smtp_server.php */
    public static function start(array $scenario = []): self
    {
        $dir = T::dir();
        $scenario += ['user' => 'pub@example.com', 'pass' => 'S3cret-pass', 'pem' => self::pem(), 'transcript' => "$dir/transcript.json"];
        file_put_contents("$dir/scenario.json", json_encode($scenario));
        $s = new self();
        $s->transcript = $scenario['transcript'];
        $s->proc = proc_open([PHP_BINARY, __DIR__ . '/smtp_server.php', "$dir/scenario.json"], [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        stream_set_timeout($pipes[1], 10);
        $first = (string) fgets($pipes[1]);
        if (preg_match('/^PORT:(\d+)/', $first, $m) !== 1) {
            throw new RuntimeException('mock SMTP server did not start');
        }
        $s->port = (int) $m[1];
        return $s;
    }

    /** @return array<string,mixed> */
    public function finish(): array
    {
        usleep(100000);
        proc_terminate($this->proc);
        proc_close($this->proc);
        return json_decode((string) file_get_contents($this->transcript), true) ?: [];
    }

    /** Connection settings for SmtpClient. */
    public function conn(array $over = []): array
    {
        return $over + ['host' => '127.0.0.1', 'port' => $this->port, 'timeout' => 5, 'verify' => false, 'helo' => 'client.test'];
    }

    private static function pem(): string
    {
        if (self::$pem === null) {
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
            $csr = openssl_csr_new(['commonName' => 'localhost'], $key, ['digest_alg' => 'sha256']);
            $crt = openssl_csr_sign($csr, null, $key, 1, ['digest_alg' => 'sha256']);
            openssl_x509_export($crt, $certPem);
            openssl_pkey_export($key, $keyPem);
            self::$pem = T::dir() . '/server.pem';
            file_put_contents(self::$pem, $certPem . $keyPem);
        }
        return self::$pem;
    }
}
