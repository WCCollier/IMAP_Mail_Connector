<?php
declare(strict_types=1);

/* Usage: php tests/run.php     No PHPUnit, network or imap extension needed. */

require dirname(__DIR__) . '/app/bootstrap.php';
ini_set('display_errors', 'stderr');
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $msg, string $file, int $line): bool {
    if ((error_reporting() & $no) === 0) {
        return true;        // silenced with @
    }
    throw new ErrorException($msg, 0, $no, $file, $line);
});

final class T
{
    public static int $pass = 0;
    public static int $fail = 0;
    public static int $asserts = 0;
    /** @var string[] */
    private static array $dirs = [];

    public static function test(string $name, callable $fn): void
    {
        try {
            $fn();
            self::$pass++;
        } catch (\Throwable $e) {
            self::$fail++;
            echo "FAIL  $name\n      " . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . "\n";
        }
    }

    public static function same(mixed $want, mixed $got, string $note = ''): void
    {
        self::$asserts++;
        if ($want !== $got) {
            throw new RuntimeException("$note want " . var_export($want, true) . ' got ' . var_export($got, true));
        }
    }

    public static function true(bool $v, string $note = ''): void
    {
        self::same(true, $v, $note);
    }

    public static function has(string $needle, string $hay): void
    {
        self::$asserts++;
        if (!str_contains($hay, $needle)) {
            throw new RuntimeException("missing [$needle] in [$hay]");
        }
    }

    public static function lacks(string $needle, string $hay): void
    {
        self::$asserts++;
        if (str_contains($hay, $needle)) {
            $at = max(0, (int) strpos($hay, $needle) - 100);
            throw new RuntimeException("unexpected [$needle] near [" . substr($hay, $at, 250) . ']');
        }
    }

    public static function error(int $status, string $code, callable $fn, string $note = ''): MailApi\ApiError
    {
        try {
            $fn();
        } catch (MailApi\ApiError $e) {
            self::same("$status $code", $e->status . ' ' . $e->errorCode, $note);
            return $e;
        }
        self::$asserts++;
        throw new RuntimeException("$note expected error $code, got none");
    }

    public static function dir(): string
    {
        $d = sys_get_temp_dir() . '/mailapi-test-' . bin2hex(random_bytes(6));
        mkdir($d, 0700);
        return self::$dirs[] = $d;
    }

    public static function cleanup(): void
    {
        foreach (self::$dirs as $d) {
            $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($it as $f) {
                $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
            }
            rmdir($d);
        }
    }
}

require __DIR__ . '/FakeMailbox.php';
require __DIR__ . '/FakeOutbound.php';
require __DIR__ . '/SmtpServer.php';
foreach (glob(__DIR__ . '/*Test.php') ?: [] as $f) {    $before = [T::$pass, T::$fail];
    require $f;
    printf("%-24s %3d passed, %d failed\n", basename($f, '.php'), T::$pass - $before[0], T::$fail - $before[1]);
}
T::cleanup();
printf("\nTOTAL: %d tests passed, %d failed, %d assertions\n", T::$pass, T::$fail, T::$asserts);
exit(T::$fail === 0 && T::$pass > 0 ? 0 : 1);
