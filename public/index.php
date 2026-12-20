<?php
declare(strict_types=1);

/*
 * Public front controller. Contains no secrets and no logic.
 * Default layout: this file in ~/public_html/mailapi/, the private code in ~/mailapi-private/.
 * If your layout differs, change $home below to the full path of the private directory.
 */

ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

$home = getenv('MAILAPI_HOME') ?: dirname(__DIR__, 2) . '/mailapi-private';

if (!is_file($home . '/app/bootstrap.php')) {
    http_response_code(500);
    header('Content-Type: application/json');
    echo '{"ok":false,"error":{"code":"internal_error","message":"Internal error."}}';
    exit;
}

require $home . '/app/bootstrap.php';
MailApi\Kernel::run($home);
