<?php
declare(strict_types=1);

use MailApi\ApiError;
use MailApi\SmtpClient;

/*
 * SmtpClient against a real TLS server socket on 127.0.0.1 (tests/smtp_server.php, run as a child process
 * with a self-signed certificate made by openssl for the test). Nothing leaves the machine.
 */
$run = static function (array $scenario, array $connOver = [], string $to = 'a@example.net', ?string $body = null, ?array &$transcript = null): ?ApiError {
    $server = SmtpServer::start($scenario);
    $error = null;
    try {
        (new SmtpClient())->send($server->conn($connOver), 'pub@example.com', 'S3cret-pass', 'pub@example.com', [$to],
            $body ?? "Subject: t\r\n\r\nhello\r\n", microtime(true) + 12);
    } catch (ApiError $e) {
        $error = $e;
    }
    $transcript = $server->finish();
    return $error;
};
$codes = static fn (?ApiError $e): string => $e === null ? 'ok' : $e->status . ' ' . $e->errorCode;

T::test('SMTP: TLS handshake, EHLO, AUTH PLAIN, MAIL, RCPT, DATA, QUIT', static function () use ($run, $codes): void {
    $e = $run([], [], 'a@example.net', "Subject: t\r\n\r\nhello\r\n", $t);
    T::same('ok', $codes($e));
    T::same(true, $t['tls']);
    T::same('client.test', $t['ehlo']);
    T::same('PLAIN', $t['auth']['mech']);
    T::same(['pub@example.com', 'S3cret-pass'], $t['auth']['steps']);
    T::same('<pub@example.com>', $t['mail_from']);
    T::same(['a@example.net'], $t['rcpt']);
    T::same("Subject: t\r\n\r\nhello\r\n", $t['data']);
    T::same(true, $t['quit']);
    T::same(['EHLO client.test', '[auth data]', 'MAIL FROM:<pub@example.com>', 'RCPT TO:<a@example.net>', 'DATA', 'QUIT'], $t['commands']);
});

T::test('SMTP: AUTH LOGIN when PLAIN is not advertised', static function () use ($run, $codes): void {
    T::same('ok', $codes($run(['caps' => ['AUTH LOGIN', 'SIZE 1000000']], [], 'a@example.net', null, $t)));
    T::same(['LOGIN', ['pub@example.com', 'S3cret-pass']], [$t['auth']['mech'], $t['auth']['steps']]);
});

T::test('SMTP: legacy AUTH= line is understood, PLAIN preferred over LOGIN', static function () use ($run, $codes): void {
    T::same('ok', $codes($run(['caps' => ['AUTH=LOGIN PLAIN']], [], 'a@example.net', null, $t)));
    T::same('PLAIN', $t['auth']['mech']);
    T::same(['AUTH' => 'LOGIN PLAIN', 'SIZE' => '100', 'PIPELINING' => ''], SmtpClient::capabilities(['host', 'AUTH=LOGIN PLAIN', 'SIZE 100', 'PIPELINING']));
});

T::test('SMTP: a 504 for PLAIN falls back to LOGIN; no mechanism is an error', static function () use ($run, $codes): void {
    T::same('ok', $codes($run(['plain_504' => true], [], 'a@example.net', null, $t)));
    T::same('LOGIN', $t['auth']['mech']);
    T::same('502 smtp_auth_unsupported', $codes($run(['caps' => ['8BITMIME']], [], 'a@example.net', null, $t)));
    T::same(null, $t['data']);
});

T::test('SMTP: rejected password is 502 smtp_auth_failed with no server text, and nothing is sent', static function () use ($run, $codes): void {
    $e = $run(['pass' => 'different'], [], 'a@example.net', null, $t);
    T::same('502 smtp_auth_failed', $codes($e));
    T::lacks('credentials', $e->getMessage());
    T::lacks('5.7.8', $e->getMessage());
    T::true(!isset($t['mail_from']) && $t['data'] === null);
    T::same('502 smtp_auth_failed', $codes($run(['pass' => 'different', 'caps' => ['AUTH LOGIN']], [], 'a@example.net', null, $t)), 'LOGIN too');
});

T::test('SMTP: a rejected recipient is 422 and DATA is never sent', static function () use ($run, $codes): void {
    $e = $run(['reject_rcpt' => ['bad@example.net']], [], 'bad@example.net', null, $t);
    T::same('422 smtp_recipient_rejected', $codes($e));
    T::lacks('bad@example.net', $e->getMessage());
    T::same(null, $t['data']);
    T::same(true, $t['quit']);
    T::same('502 smtp_temporary_failure', $codes($run(['temp_rcpt' => ['t@example.net']], [], 't@example.net', null, $t)));
});

T::test('SMTP: sender rejected 422, DATA refused 502, size limit 422', static function () use ($run, $codes): void {
    T::same('422 smtp_sender_rejected', $codes($run(['mail_reply' => '553 5.1.8 sender not allowed'], [], 'a@example.net', null, $t)));
    T::same('502 smtp_data_rejected', $codes($run(['data_reply' => '554 5.7.1 spam'], [], 'a@example.net', null, $t)));
    T::same('502 smtp_temporary_failure', $codes($run(['data_reply' => '451 4.7.1 later'], [], 'a@example.net', null, $t)));
    T::same('422 smtp_message_too_large', $codes($run(['caps' => ['AUTH PLAIN', 'SIZE 20']], [], 'a@example.net', null, $t)));
    T::same(false, isset($t['mail_from']));
});

T::test('SMTP: dot-stuffing on the wire, and the pure function', static function () use ($run, $codes): void {
    $body = "Subject: dots\r\n\r\n.leading\r\nmiddle\r\n.\r\n..two\r\nend";
    T::same('ok', $codes($run([], [], 'a@example.net', $body, $t)));
    T::same("Subject: dots\r\n\r\n..leading\r\nmiddle\r\n..\r\n...two\r\nend\r\n", $t['data']);
    T::same("..a\r\nb\r\n", SmtpClient::dotStuff(".a\nb"));
    T::same("x\r\n..\r\n", SmtpClient::dotStuff("x\r.\r\n"), 'bare CR and LF become CRLF');
});

T::test('SMTP: bad greeting and a silent server', static function () use ($run, $codes): void {
    T::same('502 smtp_protocol_error', $codes($run(['greeting' => '554 no service here'], [], 'a@example.net', null, $t)));
    $e = $run(['hang' => true], ['timeout' => 1], 'a@example.net', null, $t);
    T::same('502 smtp_timeout', $codes($e));
});

T::test('SMTP: connection refused is 502 smtp_connect_failed', static function (): void {
    $probe = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int) substr((string) strrchr((string) stream_socket_get_name($probe, false), ':'), 1);
    fclose($probe);
    $e = T::error(502, 'smtp_connect_failed', static fn () => (new SmtpClient())->send(
        ['host' => '127.0.0.1', 'port' => $port, 'timeout' => 2, 'verify' => false, 'helo' => ''], 'u@example.com', 'p', 'u@example.com', ['a@example.net'], "x\r\n", microtime(true) + 5));
    T::lacks('127.0.0.1', $e->getMessage());
});

T::test('SMTP: certificate checking is on for verify=true (self-signed server is refused)', static function () use ($run, $codes): void {
    $e = $run([], ['verify' => true], 'a@example.net', null, $t);
    T::same('502 smtp_tls_failed', $codes($e));
    T::same(null, $t['data']);
    T::same([], $t['commands']);
});

T::test('SMTP: multi-line replies are read to the end', static function () use ($run, $codes): void {
    $caps = ['PIPELINING', 'SIZE 35882577', 'ETRN', 'STARTTLS', 'ENHANCEDSTATUSCODES', 'AUTH PLAIN LOGIN', 'AUTH=PLAIN LOGIN', '8BITMIME', 'DSN'];
    T::same('ok', $codes($run(['caps' => $caps], [], 'a@example.net', null, $t)));
    T::same(['a@example.net'], $t['rcpt']);
});
