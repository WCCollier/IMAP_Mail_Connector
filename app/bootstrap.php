<?php
declare(strict_types=1);

/* Private application bootstrap. Must live OUTSIDE the web root. */

umask(0077);
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
ini_set('zend.exception_ignore_args', '1');
date_default_timezone_set('UTC');

spl_autoload_register(static function (string $class): void {
    if (strncmp($class, 'MailApi\\', 8) !== 0) {
        return;
    }
    $file = __DIR__ . '/src/' . substr($class, 8) . '.php';
    if (preg_match('/^MailApi\\\\[A-Za-z]+$/D', $class) === 1 && is_file($file)) {
        require $file;
    }
});
