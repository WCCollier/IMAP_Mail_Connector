<?php
declare(strict_types=1);

/*
 * One-connection SMTP server over implicit TLS, for tests only. Run by tests/SmtpServer.php as a child
 * process: php smtp_server.php <scenario.json>. It prints "PORT:<n>" when it listens on 127.0.0.1 and
 * writes what it saw to the scenario's "transcript" file. It talks to no one but the test.
 */
set_time_limit(25);
$cfg = json_decode((string) file_get_contents($argv[1]), true);
$ctx = stream_context_create(['ssl' => ['local_cert' => $cfg['pem'], 'verify_peer' => false, 'allow_self_signed' => true]]);
$srv = stream_socket_server('tcp://127.0.0.1:0', $en, $es, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
echo 'PORT:' . substr((string) strrchr((string) stream_socket_get_name($srv, false), ':'), 1) . "\n";
fflush(STDOUT);
$log = ['tls' => false, 'commands' => [], 'data' => null, 'auth' => null];
$save = static function () use (&$log, $cfg): void {
    file_put_contents($cfg['transcript'], json_encode($log));
};
$save();
$c = @stream_socket_accept($srv, 15);
if ($c === false) {
    exit(1);
}
stream_set_timeout($c, 10);
$log['tls'] = @stream_socket_enable_crypto($c, true, STREAM_CRYPTO_METHOD_TLS_SERVER);
$save();
if (!$log['tls']) {
    exit(0);
}
$say = static fn (string $s) => fwrite($c, $s . "\r\n");
if (($cfg['hang'] ?? false) === true) {
    sleep(8);
    exit(0);
}
$say($cfg['greeting'] ?? '220 mock.test ESMTP ready');
if (!str_starts_with($cfg['greeting'] ?? '220', '220')) {
    exit(0);
}
$authOk = false;
while (($line = fgets($c, 8192)) !== false) {
    $line = rtrim($line, "\r\n");
    $log['commands'][] = str_starts_with($line, 'AUTH') || ($log['auth'] !== null && $log['auth']['open']) ? '[auth data]' : $line;
    $u = strtoupper($line);
    if ($log['auth'] !== null && $log['auth']['open']) {
        // continuation of AUTH LOGIN
        $log['auth']['steps'][] = base64_decode($line);
        if (count($log['auth']['steps']) === 1) {
            $say('334 UGFzc3dvcmQ6');
        } else {
            $log['auth']['open'] = false;
            $authOk = $log['auth']['steps'] === [$cfg['user'], $cfg['pass']];
            $say($authOk ? '235 2.7.0 ok' : '535 5.7.8 bad credentials');
        }
    } elseif (str_starts_with($u, 'EHLO')) {
        $log['ehlo'] = substr($line, 5);
        $caps = $cfg['caps'] ?? ['AUTH PLAIN LOGIN', '8BITMIME'];
        $say('250-mock.test greets you');
        foreach (array_slice($caps, 0, -1) as $cap) {
            $say('250-' . $cap);
        }
        $say('250 ' . ($caps === [] ? 'HELP' : end($caps)));
    } elseif (str_starts_with($u, 'AUTH PLAIN')) {
        if (($cfg['plain_504'] ?? false) === true) {
            $log['auth'] = ['mech' => 'PLAIN-refused', 'open' => false, 'steps' => []];
            $say('504 5.5.4 mechanism not available');
            continue;
        }
        $parts = explode("\0", (string) base64_decode(substr($line, 11)));
        $log['auth'] = ['mech' => 'PLAIN', 'open' => false, 'steps' => array_slice($parts, 1)];
        $authOk = ($cfg['accept_any_auth'] ?? false) || array_slice($parts, 1) === [$cfg['user'], $cfg['pass']];
        $say($authOk ? '235 2.7.0 ok' : ($cfg['auth_reply'] ?? '535 5.7.8 bad credentials'));
    } elseif ($u === 'AUTH LOGIN') {
        $log['auth'] = ['mech' => 'LOGIN', 'open' => true, 'steps' => []];
        $say('334 VXNlcm5hbWU6');
    } elseif (str_starts_with($u, 'MAIL FROM:')) {
        $log['mail_from'] = substr($line, 10);
        $say($authOk ? ($cfg['mail_reply'] ?? '250 ok') : '530 5.7.0 authentication required');
    } elseif (str_starts_with($u, 'RCPT TO:')) {
        $rcpt = trim(substr($line, 8), '<>');
        $log['rcpt'][] = $rcpt;
        $say(in_array($rcpt, $cfg['reject_rcpt'] ?? [], true) ? '550 5.1.1 no such user' : (in_array($rcpt, $cfg['temp_rcpt'] ?? [], true) ? '451 4.3.0 try later' : '250 ok'));
    } elseif ($u === 'DATA') {
        $say('354 end with <CRLF>.<CRLF>');
        $data = '';
        while (($l = fgets($c, 8192)) !== false) {
            if ($l === ".\r\n") {
                break;
            }
            $data .= $l;
        }
        $log['data'] = $data;
        $say($cfg['data_reply'] ?? '250 2.0.0 queued as TESTID');
    } elseif ($u === 'QUIT') {
        $log['quit'] = true;
        $say('221 bye');
        break;
    } else {
        $say('500 5.5.1 unknown command');
    }
    $save();
}
$save();
