<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Attachment transfer in constant memory, using two temporary files:
 * IMAP -> encoded file -> decoded file (counted and hashed) -> client.
 * Decoding finishes before the first byte is sent, so errors still get a proper status code.
 */
final class PartStream
{
    private const CHUNK = 49152;            // a multiple of 3, so base64 chunks join without padding

    /**
     * A read/write file that is already unlinked: it has no name to open and the system frees
     * it when the request ends, even after a crash.
     * @return resource
     */
    public static function temp(string $dir)
    {
        $path = $dir . '/part-' . bin2hex(random_bytes(8));
        $h = @fopen($path, 'x+b');
        if ($h === false) {
            throw new \RuntimeException('temporary file not writable');
        }
        @unlink($path);
        return $h;
    }

    /**
     * Decode $in into $out, stopping as soon as $max decoded bytes are exceeded.
     * @param resource $in @param resource $out
     * @return array{bytes:int,sha256:string}
     */
    public static function decode($in, string $encoding, $out, int $max): array
    {
        rewind($in);
        $hash = hash_init('sha256');
        $bytes = 0;
        $carry = '';
        do {
            $chunk = (string) stream_get_contents($in, self::CHUNK);
            $last = $chunk === '';
            [$plain, $carry] = self::step($carry . $chunk, $encoding, $last);
            $bytes += strlen($plain);
            if ($bytes > $max) {
                throw new ApiError(413, 'too_large', 'Attachment exceeds the configured size limit.');
            }
            hash_update($hash, $plain);
            if ($plain !== '' && fwrite($out, $plain) !== strlen($plain)) {
                throw new \RuntimeException('temporary file not writable');
            }
        } while (!$last);
        rewind($out);
        return ['bytes' => $bytes, 'sha256' => hash_final($hash)];
    }

    /** @return array{0:string,1:string} decoded bytes and the undecoded remainder */
    private static function step(string $data, string $encoding, bool $last): array
    {
        if ($encoding === 'base64') {
            $data = (string) preg_replace('~[^A-Za-z0-9+/]+~', '', $data);
            $keep = $last ? strlen($data) : strlen($data) - strlen($data) % 4;
            return [(string) base64_decode(substr($data, 0, $keep)), substr($data, $keep)];
        }
        if ($encoding === 'quoted-printable') {
            if ($last) {
                return [quoted_printable_decode($data), ''];
            }
            // Cut after a full line. A very long line is cut before an escape that may be incomplete.
            $nl = strrpos($data, "\n");
            $cut = $nl !== false ? $nl + 1 : 0;
            if ($cut === 0 && strlen($data) > self::CHUNK) {
                $eq = strrpos($data, '=');
                $cut = $eq !== false && $eq > strlen($data) - 200 ? $eq : strlen($data);
            }
            return [quoted_printable_decode(substr($data, 0, $cut)), substr($data, $cut)];
        }
        return [$data, ''];
    }

    /** @param resource $in @param callable(string):void $write */
    public static function copy($in, callable $write, bool $base64): void
    {
        rewind($in);
        while (($chunk = (string) stream_get_contents($in, self::CHUNK)) !== '') {
            $write($base64 ? base64_encode($chunk) : $chunk);
        }
    }
}
