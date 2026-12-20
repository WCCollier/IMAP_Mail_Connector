<?php
declare(strict_types=1);

use MailApi\Auth;
use MailApi\Config;

$home = T::dir();

/** @return array{0:int,1:string,2:string} exit code, stdout, stderr */
$cli = static function (string ...$args) use ($home): array {
    $p = proc_open([PHP_BINARY, dirname(__DIR__) . '/bin/mailapi-admin.php', "--home=$home", ...$args],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $out = (string) stream_get_contents($pipes[1]);
    $err = (string) stream_get_contents($pipes[2]);
    return [proc_close($p), $out, $err];
};
$ok = static function (string ...$args) use ($cli): string {
    [$code, $out, $err] = $cli(...$args);
    T::same(0, $code, implode(' ', $args) . ": $err");
    return $out;
};
$no = static function (string $want, string ...$args) use ($cli): void {
    [$code, , $err] = $cli(...$args);
    T::same(1, $code, implode(' ', $args));
    T::has($want, $err);
};
$config = static fn (): Config => Config::load("$home/config.php");

T::test('init creates private files', static function () use ($ok, $home): void {
    $ok('init');
    T::same([0600, 0700, 0700], [fileperms("$home/config.php") & 0777, fileperms("$home/state") & 0777, fileperms("$home/logs") & 0777]);
    $ok('init');
});

T::test('accounts: explicit mode, redaction on, no password by argument or pipe', static function () use ($ok, $no, $config): void {
    $no('--mode=client or --mode=stored', 'account:add', 'main', '--user=main@example.com');
    $no('never given as options', 'account:add', 'main', '--user=main@example.com', '--mode=stored', '--password=x');
    $no('interactive terminal', 'account:add', 'main', '--user=main@example.com', '--mode=stored');
    $no('account ids use', 'account:add', '../x', '--user=a@example.com', '--mode=client');
    $ok('account:add', 'main', '--user=main@example.com', '--mode=client');
    $ok('account:add', 'media', '--user=media@example.com', '--mode=client', '--label=Media');
    T::same([true, true], [$config()->clientMode('main'), $config()->redacts('main')]);
    $no('client mode', 'account:passwd', 'main');
    $ok('account:redact', 'media', 'off');
    $ok('account:limit', 'media', '5');
    T::same([false, 5], [$config()->redacts('media'), $config()->maxLogins('media')]);
    $no('from 1 to 29', 'account:limit', 'media', '30');
    $ok('account:limit', 'media', 'default');
    T::same(12, $config()->maxLogins('media'));
});

T::test('tokens: read-only default, one bot per mailbox, writes in one command, rotation', static function () use ($ok, $no, $config): void {
    $token = trim($ok('token:mint', 'Main bot', '--accounts=main'));
    $client = static fn (string $t) => (new Auth($config()->tokens))->authenticate("Bearer $t", time());
    $id = $client($token)->id;
    T::same([['main'], ['list', 'read']], [$client($token)->accounts, $client($token)->actions]);
    $no('already has: main', 'token:mint', 'Media bot', '--accounts=main,media');
    $media = $client(trim($ok('token:mint', 'Media bot', '--accounts=media')))->id;
    $no('already has: main', 'token:set', $media, '--accounts=media,main');
    $ok('token:allow', $id, 'seen,flag,move');
    T::same(['list', 'read', 'seen', 'flag', 'move'], $client($token)->actions);
    $ok('token:deny', $id, 'move');
    T::same(['list', 'read', 'seen', 'flag'], $client($token)->actions);
    $no('delete does not exist', 'token:allow', $id, 'delete');
    $no('delete does not exist', 'token:allow', $id, 'send,delete');
    $no('delete does not exist', 'token:mint', 'Del bot', '--accounts=media', '--actions=list,delete', '--allow-shared');
    $no('--actions must be a list of', 'token:allow', $id, 'sendmail');
    T::same(['list', 'read', 'seen', 'flag'], $config()->tokens[$id]['actions'], 'nothing changed by the refused calls');
    $ok('token:allow', $id, 'send');
    T::same(['list', 'read', 'seen', 'flag', 'send'], $client($token)->actions);
    $ok('token:deny', $id, 'send');
    T::same(['list', 'read', 'seen', 'flag'], $client($token)->actions);
    $new = trim($ok('token:rotate', $id));
    T::same([$id, ['list', 'read', 'seen', 'flag']], [$client($new)->id, $client($new)->actions]);
    T::error(401, 'unauthorized', static fn () => $client($token));
    $list = $ok('token:list');
    T::has($id, $list);
    T::lacks(substr($new, 20), $list);
    $ok('account:remove', 'main');
    T::same([], $client($new)->accounts);
    $ok('token:revoke', $id);
    T::error(401, 'unauthorized', static fn () => $client($new));
});

T::test('send scope: mint with --actions, set, never in the default, help text', static function () use ($ok, $no, $config, $cli): void {
    $t = trim($ok('token:mint', 'Sender', '--accounts=media', '--actions=list,read,send', '--allow-shared'));
    $id = substr($t, 5, 12);
    T::same(['list', 'read', 'send'], $config()->tokens[$id]['actions']);
    $ok('token:set', $id, '--actions=list');
    T::same(['list'], $config()->tokens[$id]['actions']);
    $ok('token:set', $id, '--actions=send,seen');
    T::same(['send', 'seen'], $config()->tokens[$id]['actions']);
    $no('delete does not exist', 'token:set', $id, '--actions=send,delete');
    $plain = substr(trim($ok('token:mint', 'Plain', '--accounts=media', '--allow-shared')), 5, 12);
    T::same(['list', 'read'], $config()->tokens[$plain]['actions']);
    $help = $ok('help');
    T::has('seen,flag,move,send', $help);
    T::lacks('send and delete do not exist', $help);
    T::has('delete action does not exist', $help);
    $ok('token:revoke', $id);
    $ok('token:revoke', $plain);
});

T::test('send settings: defaults, ranges, TLS-only port, hosts', static function () use ($ok, $no, $config): void {
    $c = $config();
    T::same(['localhost', 465, 15, false, '', 10, 262144, 20, 20, 3],
        array_map($c->get(...), ['smtp_host', 'smtp_port', 'smtp_timeout', 'smtp_tls_verify', 'smtp_helo_name', 'max_recipients', 'max_send_bytes',
            'max_sends_per_account_hour', 'max_sends_per_token_hour', 'max_send_auth_failures_hour']));
    $ok('config:set', 'max_recipients', '50');
    $no('1 to 50', 'config:set', 'max_recipients', '51');
    $no('1 to 100', 'config:set', 'max_sends_per_account_hour', '101');
    $no('1 to 100', 'config:set', 'max_sends_per_token_hour', '0');
    $no('value not allowed', 'config:set', 'smtp_port', '587');
    $no('value not allowed', 'config:set', 'smtp_port', '25');
    $no('value not allowed', 'config:set', 'smtp_host', 'bad host;rm');
    $no('value not allowed', 'config:set', 'smtp_host', 'a@b.com');
    $ok('config:set', 'smtp_host', 'mail.example.org');
    $ok('config:set', 'smtp_tls_verify', 'true');
    $ok('config:set', 'smtp_helo_name', 'web.example.org');
    T::same(['mail.example.org', true, 'web.example.org', 465], [$config()->get('smtp_host'), $config()->get('smtp_tls_verify'), $config()->get('smtp_helo_name'), $config()->smtp('media')['port']]);
    T::same(true, $config()->smtp('media')['verify']);
    foreach (['max_recipients', 'smtp_host', 'smtp_tls_verify', 'smtp_helo_name'] as $k) {
        $ok('config:unset', $k);
    }
    T::has('smtp_host', $ok('config:show'));
    T::has('Sends in the last hour', $ok('limits:show'));
    $ok('limits:clear-failures', 'media');
});

T::test('L4: init and check cover the private directory itself', static function () use ($ok, $cli, $home): void {
    T::same(0700, fileperms($home) & 0777);
    T::has('private directory mode 700   ok', $cli('check')[1]);
    chmod($home, 0755);
    [$code, $out] = $cli('check');
    T::same(1, $code);
    T::has('private directory mode 700   PROBLEM', $out);
    $ok('init');
    T::same(0700, fileperms($home) & 0777);
});

T::test('L5: account:test obeys the failure pause and the login budget', static function () use ($no, $ok, $home): void {
    Config::update("$home/config.php", static function (array $c): array {
        $c['accounts']['st'] = ['username' => 'st@example.com', 'credentials' => 'stored', 'password' => 'FAKE'];
        return $c;
    });
    $store = new MailApi\WindowStore("$home/state/logins.json");
    $store->hit([['fail:st', 99, 3600]], time());
    if (!extension_loaded('imap')) {
        $no('imap extension is not available', 'account:test', 'st');       // reaches the login step
        T::same(1, $store->count('acct:st', 3600, time()), 'the attempt is counted');
    }
    $store->hit([['fail:st', 99, 3600]], time());
    $store->hit([['fail:st', 99, 3600]], time());
    $no('paused after repeated', 'account:test', 'st');
    $ok('limits:clear-failures', 'st');
    for ($i = 0; $i < 12; $i++) {
        $store->hit([['acct:st', 99, 3600]], time());
    }
    $no('budget for this mailbox', 'account:test', 'st');
});

T::test('L7: limits:reset repairs a damaged counter file', static function () use ($no, $ok, $home): void {
    file_put_contents("$home/state/logins.json", '{"broken');
    $no('corrupt', 'limits:show');
    $ok('limits:reset');
    T::has('0 of 24', $ok('limits:show'));
});

T::test('M4: token:limit', static function () use ($ok, $no, $config): void {
    $id = substr(trim($ok('token:mint', 'Limited', '--accounts=media', '--allow-shared')), 5, 12);
    $ok('token:limit', $id, '5');
    T::same(5, $config()->maxTokenLogins($id));
    $no('1 to 29', 'token:limit', $id, '30');
    $ok('token:limit', $id, 'default');
    T::same(16, $config()->maxTokenLogins($id));
});

T::test('the password prompt works in a terminal and shows nothing', static function () use ($home, $config): void {
    if (!is_executable('/usr/bin/script')) {
        echo "SKIP  no /usr/bin/script for a terminal test\n";
        return;
    }
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(dirname(__DIR__) . '/bin/mailapi-admin.php') . ' ' . escapeshellarg("--home=$home")
        . ' account:add typed --user=typed@example.com --mode=stored';
    $out = (string) shell_exec('(sleep 1; echo FAKE-typed; sleep 1; echo FAKE-typed; sleep 1) | script -qec ' . escapeshellarg($cmd) . ' /dev/null 2>&1');
    T::has('Added account typed', $out);
    T::lacks('FAKE-typed', $out);
    T::same('FAKE-typed', $config()->accounts['typed']['password']);
});

T::test('settings', static function () use ($ok, $no, $config): void {
    $ok('config:set', 'read_only_mode', 'true');
    $ok('config:set', 'trusted_proxies', '192.0.2.1,192.0.2.2');
    T::same([true, ['192.0.2.1', '192.0.2.2']], [$config()->get('read_only_mode'), $config()->get('trusted_proxies')]);
    $ok('config:unset', 'read_only_mode');
    T::same(false, $config()->get('read_only_mode'));
    $no('1 to 29', 'config:set', 'max_logins_total_hour', '30');
    $no('unknown setting', 'config:set', 'nope', '1');
    T::has('log_days', $ok('config:show'));
    T::has('ALL MAILBOXES', $ok('limits:show'));
    $ok('cache:purge');
    $no('unknown command', 'nope');
});
