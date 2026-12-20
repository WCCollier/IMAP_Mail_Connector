<?php
declare(strict_types=1);

use MailApi\Auth;
use MailApi\Client;
use MailApi\Config;
use MailApi\Request;
use MailApi\Scopes;

T::test('mint: format, entropy and hash', static function (): void {
    $a = Auth::mint();
    $b = Auth::mint();
    T::true(preg_match('/^mapi_[a-f0-9]{12}_[a-f0-9]{64}$/', $a['token']) === 1);
    T::true($a['token'] !== $b['token']);
    T::same(hash('sha256', $a['token']), $a['hash']);
});

T::test('authenticate: good, bad, unknown, malformed and expired', static function (): void {
    $t = Auth::mint();
    $entry = ['label' => 'x', 'hash' => $t['hash'], 'accounts' => ['a'], 'actions' => ['list']];
    $auth = new Auth([$t['id'] => $entry]);
    $c = $auth->authenticate('Bearer ' . $t['token'], 1000);
    T::same([$t['id'], ['a'], ['list']], [$c->id, $c->accounts, $c->actions]);
    $flipped = substr($t['token'], 0, -1) . ($t['token'][-1] === '0' ? '1' : '0');
    foreach ([null, '', 'Bearer', 'Bearer x', $t['token'], 'Basic ' . $t['token'], 'Bearer ' . $flipped, 'Bearer ' . Auth::mint()['token'],
        'Bearer ' . $t['token'] . "\n", 'Bearer ' . $t['token'] . 'a', 'Bearer ' . $t['hash']] as $h) {
        T::error(401, 'unauthorized', static fn () => $auth->authenticate($h, 1000));
    }
    $old = new Auth([$t['id'] => $entry + ['expires' => 1000]]);
    T::error(401, 'unauthorized', static fn () => $old->authenticate('Bearer ' . $t['token'], 1000));
    $old->authenticate('Bearer ' . $t['token'], 999);
});

T::test('scoping by action and account', static function (): void {
    $c = new Client('id', 'l', ['one'], ['list']);
    $c->requireAction('list');
    T::error(403, 'scope_denied', static fn () => $c->requireAction('read'));
    $all = ['one' => [], 'two' => []];
    $c->requireAccount('one', $all);
    $denied = T::error(403, 'account_denied', static fn () => $c->requireAccount('two', $all));
    $missing = T::error(403, 'account_denied', static fn () => $c->requireAccount('nope', $all));
    T::same($denied->getMessage(), $missing->getMessage(), 'no account probing');
    T::error(403, 'account_denied', static fn () => $c->requireAccount('one', []));
});

T::test('reserved scopes cannot be configured', static function (): void {
    foreach (Scopes::RESERVED as $s) {
        T::true(!in_array($s, Scopes::grantable(), true));
        $threw = false;
        try {
            Config::fromArray(['tokens' => ['aaaaaaaaaaaa' => ['hash' => str_repeat('a', 64), 'accounts' => [], 'actions' => [$s]]]]);
        } catch (RuntimeException) {
            $threw = true;
        }
        T::true($threw, $s);
    }
});

T::test('config: defaults, ranges, file mode and atomic update', static function (): void {
    T::same([14, 26214400], [Config::fromArray([])->get('log_days'), Config::fromArray([])->get('max_attachment_bytes')]);
    T::same([], array_intersect(Scopes::DEFAULT, [...Scopes::WRITE, Scopes::REVEAL]), 'default token is read-only');
    T::true(!in_array('send', Scopes::DEFAULT, true), 'send is never a default');
    T::true(in_array('send', Scopes::grantable(), true) && in_array('send', Scopes::WRITE, true), 'send can be granted');
    T::same(['delete'], Scopes::RESERVED, 'only delete stays reserved');
    T::true(!in_array('delete', Scopes::grantable(), true));
    foreach (Config::DEFAULTS as $k => $v) {
        Config::checkSetting($k, $v);
    }
    foreach ([['max_logins_per_account_hour', 30], ['max_logins_total_hour', 30], ['read_only_mode', 1], ['imap_server', '{evil}INBOX'], ['nope', 1]] as [$k, $v]) {
        $threw = false;
        try {
            Config::checkSetting($k, $v);
        } catch (InvalidArgumentException) {
            $threw = true;
        }
        T::true($threw, $k);
    }
    $f = T::dir() . '/config.php';
    Config::update($f, static function (array $c): array {
        $c['accounts']['a'] = ['username' => 'u@example.com', 'password' => "q'uo\\te\$x <?php"];
        return $c;
    });
    T::same(0600, fileperms($f) & 0777);
    T::same("q'uo\\te\$x <?php", Config::load($f)->accounts['a']['password']);
    chmod($f, 0644);
    $threw = false;
    try {
        Config::load($f);
    } catch (RuntimeException) {
        $threw = true;
    }
    T::true($threw, 'world-readable config must be refused');
});

T::test('the example config is valid', static function (): void {
    $c = Config::fromArray(require dirname(__DIR__) . '/config.example.php');
    T::same([true, false], [$c->clientMode('example-main'), $c->clientMode('example-media')]);
    T::same([12, 6], [$c->maxLogins('example-main'), $c->maxLogins('example-media')]);
});

T::test('account entries: defaults and invalid combinations', static function (): void {
    $make = static fn (array $a): Config => Config::fromArray(['accounts' => ['a' => $a + ['username' => 'u']]]);
    T::true($make(['password' => 'x'])->redacts('a'), 'redaction is on by default');
    T::same(false, $make(['password' => 'x'])->clientMode('a'));
    foreach ([[], ['credentials' => 'client', 'password' => 'left over'], ['credentials' => 'other'], ['password' => 'x', 'redact' => 'no'],
        ['password' => 'x', 'max_logins_hour' => 30], ['credentials' => 'stored']] as $i => $a) {
        $threw = false;
        try {
            $make($a);
        } catch (RuntimeException) {
            $threw = true;
        }
        T::true($threw, "case $i");
    }
});

T::test('the mailbox password header is isolated, single-use and not dumpable', static function (): void {
    $r = new Request('GET', '/', [], '', ['HTTP_X_MAILBOX_PASSWORD' => 'FAKE-pw', 'REDIRECT_HTTP_X_MAILBOX_PASSWORD' => 'FAKE-pw', 'HTTPS' => 'on']);
    T::same(['HTTPS' => 'on'], $r->server);
    T::lacks('FAKE-pw', print_r($r, true));
    T::same(['FAKE-pw', null], [$r->takePassword(), $r->takePassword()]);
    T::same(null, (new Request('GET', '/', [], '', ['HTTP_X_MAILBOX_PASSWORD_OTHER' => 'x']))->takePassword());
});

T::test('HTTPS detection trusts only the server', static function (): void {
    $r = static fn (array $s, array $p = []): bool => (new Request('GET', '/', [], '', $s))->isHttps($p);
    T::true($r(['HTTPS' => 'on']));
    T::true($r(['HTTPS' => '1']));
    T::true($r(['REQUEST_SCHEME' => 'https']));
    T::same(false, $r([]));
    T::same(false, $r(['HTTPS' => 'off', 'SERVER_PORT' => '443']));
    T::same(false, $r(['HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.9']));
    T::true($r(['HTTP_X_FORWARDED_PROTO' => 'https', 'REMOTE_ADDR' => '203.0.113.9'], ['203.0.113.9']));
    T::same(false, $r(['HTTP_X_FORWARDED_PROTO' => 'http', 'REMOTE_ADDR' => '203.0.113.9'], ['203.0.113.9']));
});

T::test('Authorization header fallbacks', static function (): void {
    T::same('Bearer x', (new Request('GET', '/', [], '', ['HTTP_AUTHORIZATION' => 'Bearer x']))->authorization());
    T::same('Bearer y', (new Request('GET', '/', [], '', ['REDIRECT_HTTP_AUTHORIZATION' => 'Bearer y']))->authorization());
    T::same(null, (new Request('GET', '/'))->authorization());
});
