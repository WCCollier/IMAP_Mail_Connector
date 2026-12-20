<?php
declare(strict_types=1);

/* End to end over HTTP with PHP's built-in server on loopback (no outside network, no Apache). */

use MailApi\Auth;
use MailApi\Config;

$home = T::dir();
$token = Auth::mint();
Config::update($home . '/config.php', static fn (array $c): array => [
    'accounts' => ['one' => ['username' => 'one@example.com', 'credentials' => 'client']],
    'tokens' => [$token['id'] => ['hash' => $token['hash'], 'accounts' => ['one'], 'actions' => ['list', 'attachment']]],
] + $c);
symlink(dirname(__DIR__) . '/app', $home . '/app');

$port = random_int(20000, 40000);
$server = proc_open(
    [PHP_BINARY, '-d', 'memory_limit=24M', '-d', 'variables_order=EGPCS', '-S', "127.0.0.1:$port", __DIR__ . '/http/router.php'],
    [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
    $pipes,
    null,
    ['MAILAPI_HOME' => $home],
);
for ($i = 0; $i < 100; $i++) {
    $s = @fsockopen('127.0.0.1', $port, $errno, $error, 0.1);
    if ($s !== false) {
        fclose($s);
        break;
    }
    usleep(50000);
}

/** @return array{0:int,1:array<string,string>,2:string} */
$call = static function (string $path, array $headers = []) use ($port): array {
    $lines = array_map(static fn (string $k, string $v): string => "$k: $v", array_keys($headers), $headers);
    $body = (string) file_get_contents("http://127.0.0.1:$port/mailapi$path", false,
        stream_context_create(['http' => ['header' => $lines, 'ignore_errors' => true, 'timeout' => 30]]));
    $h = [];
    foreach (array_slice($http_response_header, 1) as $line) {
        [$k, $v] = explode(':', $line, 2) + [1 => ''];
        $h[strtolower($k)] = trim($v);
    }
    return [(int) substr($http_response_header[0], 9, 3), $h, $body];
};
$auth = ['Authorization' => 'Bearer ' . $token['token'], 'X-Mailbox-Password' => 'FAKE-client-pw'];

T::test('the shipped index.php starts and refuses plain HTTP', static function () use ($call): void {
    foreach (['/v1/health', '/index.php/v1/health'] as $path) {
        [$status, $h, $body] = $call($path, ['X-Test-Real-Index' => '1']);
        T::same([403, 'https_required'], [$status, json_decode($body, true)['error']['code'] ?? null], $path);
        T::same(['application/json; charset=utf-8', 'no-store, private', 'nosniff'], [$h['content-type'], $h['cache-control'], $h['x-content-type-options']]);
        T::true(!isset($h['x-powered-by']));
    }
});

T::test('both URL forms work and credentials are scrubbed from globals', static function () use ($call, $auth): void {
    foreach (['/v1/messages?account=one', '/index.php/v1/messages?account=one'] as $path) {
        [$status, $h, $body] = $call($path, $auth);
        T::same([200, 'yes'], [$status, $h['x-test-scrubbed']], $path);
        T::has('user one@example.com', $body);
    }
    [$status, $h] = $call('/v1/messages?account=one');
    T::same([401, 'Bearer'], [$status, $h['www-authenticate']]);
});

T::test('a 20 MB attachment streams within a 24 MB memory limit', static function () use ($call, $auth, $home): void {
    $size = intdiv(20 * 1024 * 1024, 49152) * 49152;
    [$status, $h, $body] = $call('/v1/attachment?account=one&uid=1&part=1&format=binary', $auth);
    T::same([200, $size, (string) $size], [$status, strlen($body), $h['content-length']]);
    T::same($h['x-mailapi-sha256'], hash('sha256', $body));
    T::same('attachment; filename="attachment.bin"', $h['content-disposition']);
    [$status, , $json] = $call('/v1/attachment?account=one&uid=1&part=1', $auth);
    $d = json_decode($json, true);
    T::same([200, true], [$status, $d['untrusted']]);
    T::true(base64_decode($d['content']['data_base64'], true) === $body, 'JSON and binary carry the same bytes');
    T::true((int) file_get_contents($home . '/peak') < 8 * 1024 * 1024, 'peak memory');
    T::same([], glob($home . '/state/tmp/*'));
});

proc_terminate($server);
proc_close($server);
unlink($home . '/app');
