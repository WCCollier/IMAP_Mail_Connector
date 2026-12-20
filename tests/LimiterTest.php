<?php
declare(strict_types=1);

use MailApi\Logger;
use MailApi\PartStream;
use MailApi\WindowStore;

T::test('sliding window blocks, reports the wait and recovers', static function (): void {
    $s = new WindowStore(T::dir() . '/w.json');
    $rule = [['k', 3, 60]];
    foreach ([100, 110, 120] as $t) {
        T::same(null, $s->hit($rule, $t));
    }
    T::same(['key' => 'k', 'retry_after' => 35], $s->hit($rule, 125));
    T::same(3, $s->count('k', 60, 125), 'a refused hit is not recorded');
    T::same(null, $s->hit($rule, 160));
    T::true($s->hit($rule, 161) !== null);
});

T::test('several rules are all-or-nothing', static function (): void {
    $s = new WindowStore(T::dir() . '/w.json');
    $s->hit([['total', 2, 3600]], 10);
    T::same(null, $s->hit([['a', 5, 3600], ['total', 2, 3600]], 11));
    T::same('total', $s->hit([['b', 5, 3600], ['total', 2, 3600]], 12)['key']);
    T::same(0, $s->count('b', 3600, 12));
    T::same('total', $s->peek([['total', 2, 3600]], 12)['key']);
    $s->reset('total', 12);
    T::same(null, $s->peek([['total', 2, 3600]], 12));
});

T::test('corrupt or unwritable state fails closed', static function (): void {
    $f = T::dir() . '/w.json';
    file_put_contents($f, '{"k":');
    foreach ([new WindowStore($f), new WindowStore('/nonexistent/dir/w.json')] as $s) {
        $threw = false;
        try {
            $s->hit([['k', 1, 60]], 1);
        } catch (RuntimeException) {
            $threw = true;
        }
        T::true($threw);
    }
});

T::test('parallel processes never exceed the limit', static function (): void {
    $f = T::dir() . '/w.json';
    $code = 'require ' . var_export(dirname(__DIR__) . '/app/bootstrap.php', true) . ';$s=new MailApi\WindowStore(' . var_export($f, true)
        . ');$n=0;for($i=0;$i<20;$i++){$n+=$s->hit([["k",50,3600]],1000)===null?1:0;}echo $n;';
    $procs = [];
    for ($i = 0; $i < 6; $i++) {
        $procs[] = popen(escapeshellarg(PHP_BINARY) . ' -r ' . escapeshellarg($code), 'r');
    }
    $sum = 0;
    foreach ($procs as $p) {
        $sum += (int) stream_get_contents($p);
        pclose($p);
    }
    T::same(50, $sum);
    T::same(50, (new WindowStore($f))->count('k', 3600, 1000));
});

T::test('logger: field allowlist, size cap and 14-day retention', static function (): void {
    $d = T::dir();
    $l = new Logger($d, 300, 14);
    $day = 86400;
    $now = (int) strtotime('2026-12-16 12:00:00 UTC');
    $names = static fn (): array => array_map('basename', glob("$d/api-*") ?: []);
    $l->write(['token' => 't', 'endpoint' => 'search', 'status' => 200, 'subject' => 'SECRET', 'password' => 'SECRET'], $now);
    $line = json_decode((string) file_get_contents("$d/api-2026-12-16.log"), true);
    T::same(['endpoint', 'status', 'time', 'token'], (static function (array $k): array { sort($k); return $k; })(array_keys($line)));
    for ($i = 0; $i < 60; $i++) {
        $l->write(['token' => 't', 'endpoint' => 'x', 'status' => $i], $now);
    }
    T::same(['api-2026-12-16.1.log', 'api-2026-12-16.log'], $names());
    T::true(filesize("$d/api-2026-12-16.1.log") < 500);
    T::has('"status":59', (string) file_get_contents("$d/api-2026-12-16.log"));
    $l->write(['token' => 't', 'status' => 1], $now + 13 * $day);
    T::same(3, count($names()), 'kept on day 14');
    $l->write(['token' => 't', 'status' => 1], $now + 14 * $day);
    T::same(['api-2026-12-29.log', 'api-2026-12-30.log'], $names(), 'deleted on day 15');
});

T::test('attachment decoding: chunk borders, limits and encodings', static function (): void {
    $run = static function (string $encoded, string $encoding, int $max = 10000000): array {
        $d = T::dir();
        [$in, $out] = [PartStream::temp($d), PartStream::temp($d)];
        T::same([], glob("$d/*"), 'temporary files have no name');
        fwrite($in, $encoded);
        $info = PartStream::decode($in, $encoding, $out, $max);
        return [$info, (string) stream_get_contents($out)];
    };
    $data = random_bytes(200001);
    foreach (['base64' => chunk_split(base64_encode($data)), 'quoted-printable' => quoted_printable_encode($data), 'none' => $data] as $enc => $wire) {
        [$info, $got] = $run($wire, $enc);
        T::true($got === $data, "$enc round trip");
        T::same(['bytes' => 200001, 'sha256' => hash('sha256', $data)], $info, $enc);
    }
    T::true($run(str_repeat('=41', 60000), 'quoted-printable')[1] === str_repeat('A', 60000), 'one very long line');
    T::same('', $run('', 'base64')[1]);
    T::same(200001, $run($data, 'none', 200001)[0]['bytes']);
    T::error(413, 'too_large', static fn () => $run($data, 'none', 200000));
});
