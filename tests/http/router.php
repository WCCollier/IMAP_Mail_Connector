<?php
declare(strict_types=1);

/* Router for PHP's built-in server, started by HttpTest.php. Uses a fake mailbox; test use only. */

if (PHP_SAPI !== 'cli-server') {
    exit;
}
$_SERVER['SCRIPT_NAME'] = '/mailapi/index.php';

if (isset($_SERVER['HTTP_X_TEST_REAL_INDEX'])) {        // the shipped front controller, plain HTTP
    require dirname(__DIR__, 2) . '/public/index.php';
    return;
}

require dirname(__DIR__, 2) . '/app/bootstrap.php';
require dirname(__DIR__) . '/FakeMailbox.php';
$_SERVER['HTTPS'] = 'on';
$home = (string) getenv('MAILAPI_HOME');

$request = MailApi\Request::fromGlobals();
$left = print_r([$_SERVER, $_ENV, getenv()], true);
header('X-Test-Scrubbed: ' . (str_contains($left, 'FAKE-client-pw') || str_contains($left, 'Bearer ') ? 'no' : 'yes'));

$kernel = new MailApi\Kernel(MailApi\Config::load($home . '/config.php'), $home, static function (array $a): FakeMailbox {
    $size = 20 * 1024 * 1024;
    $part = FakeMailbox::text('application', 'zip', '', 'base64', ['bytes' => (int) ($size * 1.37), 'disposition' => 'attachment']);
    $write = static function ($stream) use ($size): void {
        $line = chunk_split(base64_encode(str_repeat("mailapi-data", 4)), 64);      // 48 bytes a line
        $block = str_repeat($line, 1024);
        for ($done = 0; $done + 49152 <= $size; $done += 49152) {
            fwrite($stream, $block);
        }
    };
    return new FakeMailbox([1 => FakeMailbox::message(1, 'user ' . $a['username'], FakeMailbox::multi('mixed', [$part]), ['1' => $write])]);
});
$kernel->handle($request)->send();
file_put_contents($home . '/peak', (string) memory_get_peak_usage(true));
