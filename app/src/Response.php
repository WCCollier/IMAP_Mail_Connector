<?php
declare(strict_types=1);

namespace MailApi;

/** A JSON response, or an attachment streamed from a temporary file. */
final class Response
{
    /**
     * @param array<string,mixed> $data the JSON document; in stream mode, the envelope without the file
     * @param resource|null $stream decoded attachment
     * @param bool $binary send the bare bytes instead of JSON with data_base64
     */
    public function __construct(
        public readonly int $status,
        public readonly array $data,
        private readonly mixed $stream = null,
        public readonly bool $binary = false,
    ) {
    }

    public static function error(ApiError $e, string $requestId): self
    {
        return new self($e->status, ['ok' => false, 'error' => $e->toArray(), 'request_id' => $requestId]);
    }

    private static function json(array $data): string
    {
        return json_encode($data, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR) . "\n";
    }

    /** The whole body as one string. For tests and small responses. */
    public function body(): string
    {
        $out = '';
        $this->write(static function (string $s) use (&$out): void {
            $out .= $s;
        });
        return $out;
    }

    /** @param callable(string):void $write */
    public function write(callable $write): void
    {
        if ($this->stream === null) {
            $write(self::json($this->data));
            return;
        }
        if ($this->binary) {
            PartStream::copy($this->stream, $write, false);
            return;
        }
        // Encode the envelope around a random marker, then put the file where the marker is.
        $marker = bin2hex(random_bytes(16));
        $data = $this->data;
        $data['content']['data_base64'] = $marker;
        [$head, $tail] = explode($marker, self::json($data), 2);
        $write($head);
        PartStream::copy($this->stream, $write, true);
        $write($tail);
    }

    /** @return array<string,string> */
    public function headers(): array
    {
        $h = [
            'Content-Type' => 'application/json; charset=utf-8',
            'Cache-Control' => 'no-store, private',
            'X-LiteSpeed-Cache-Control' => 'no-cache',      // keep LiteSpeed's own page cache out of this
            'X-Content-Type-Options' => 'nosniff',
            'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'; sandbox",
            'Referrer-Policy' => 'no-referrer',
            'X-Robots-Tag' => 'noindex, nofollow',
        ];
        if ($this->binary) {
            // Fixed type and name: nothing chosen by the sender reaches a header.
            $h['Content-Type'] = 'application/octet-stream';
            $h['Content-Disposition'] = 'attachment; filename="attachment.bin"';
            $h['Content-Length'] = (string) $this->data['metadata']['bytes'];
            $h['X-Mailapi-Untrusted'] = 'true';
            $h['X-Mailapi-Sha256'] = $this->data['metadata']['sha256'];
        }
        if ($this->status === 401) {
            $h['WWW-Authenticate'] = 'Bearer';
        }
        if (isset($this->data['error']['retry_after'])) {
            $h['Retry-After'] = (string) (int) $this->data['error']['retry_after'];
        }
        return $h;
    }

    public function send(): void
    {
        while (ob_get_level() > 0 && @ob_end_clean()) {
            // PHP's output buffers would otherwise hold a whole attachment in memory
        }
        http_response_code($this->status);
        header_remove('X-Powered-By');
        foreach ($this->headers() as $k => $v) {
            header("$k: $v");
        }
        $this->write(static function (string $s): void {
            echo $s;
            flush();
        });
    }
}
