#!/usr/bin/env php
<?php
declare(strict_types=1);

/* Admin tool. Passwords are prompted for, never accepted as arguments. */

namespace MailApi;

if (PHP_SAPI !== 'cli') {
    if (PHP_SAPI !== 'cgi-fcgi' || isset($_SERVER['REQUEST_METHOD'])) {
        http_response_code(404);
        exit;
    }
    echo "This is the CGI build of PHP. Run this tool with the command-line PHP binary.\n";
    exit(1);
}

require dirname(__DIR__) . '/app/bootstrap.php';
ini_set('display_errors', 'stderr');

const USAGE = <<<'TXT'
Usage: php bin/mailapi-admin.php <command> [arguments]

  init                                   create config.php and the private directories
  check                                  check PHP, extensions and permissions (no login)

  account:list
  account:add <id> --user=<address> --mode=client|stored [--label=<text>]
                                         client: the bot sends the password with each request
                                         stored: the password is kept in config.php
  account:mode <id> client|stored        switch; "client" deletes the stored password
  account:passwd <id>                    change the stored password
  account:redact <id> on|off             redaction of codes and reset links (on by default)
  account:limit <id> <1-29>|default      logins per hour for this mailbox
  account:remove <id>                    also removes it from every token
  account:test <id>                      one real IMAP login (counts toward the limit)

  token:list
  token:mint <label> --accounts=a,b [--actions=list,read] [--expires=YYYY-MM-DD]
  token:allow <token-id> seen,flag,move,send   add actions (this is how writes and sending are enabled)
  token:deny <token-id> seen,flag,move,send    remove actions
  token:set <token-id> [--accounts=a,b] [--actions=list,read]     replace the allowlists
  token:limit <token-id> <1-29>|default  logins per hour for this token
  token:rotate <token-id>             new secret, same id and rights; the old one stops now
  token:revoke <token-id>
  A mailbox belongs to one token. Add --allow-shared to mint/set to override that.

  config:show                            settings in effect (never passwords or hashes)
  config:set <name> <value>              lists are comma-separated; true/false for switches
  config:unset <name>                    go back to the default

  limits:show
  limits:clear-failures <account>        resume logins and sending after a password problem
  limits:reset                           set every counter to zero (repairs a damaged counter file)
  cache:purge                            delete all cached mail data
  cache:sweep                            delete expired cached mail data; prints nothing, for cron

Actions: list, read, attachment, raw; writes: seen, flag, move; send (SMTP, from the account's own address); special: reveal_sensitive.
A delete action does not exist and cannot be granted.
Options: --home=<private dir> when it is not the directory above bin/.

TXT;

function out(string $s): void
{
    fwrite(STDOUT, $s . "\n");
}

function fail(string $s): never
{
    fwrite(STDERR, 'Error: ' . $s . "\n");
    exit(1);
}

/** Show text from config or arguments without letting it control the terminal. */
function show(string $s): string
{
    return Text::line($s, 200);
}

function promptPassword(string $label): string
{
    if (!stream_isatty(STDIN)) {
        fail('passwords can only be typed at an interactive terminal');
    }
    $saved = trim((string) shell_exec('stty -g 2>/dev/null </dev/tty'));
    if (preg_match('/^[0-9a-zA-Z:=]+$/D', $saved) !== 1) {
        fail('cannot turn off terminal echo (stty is not available), so no password was requested');
    }
    $restore = static function () use ($saved): void {
        shell_exec('stty ' . escapeshellarg($saved) . ' </dev/tty');
    };
    register_shutdown_function($restore);
    if (function_exists('pcntl_signal')) {
        pcntl_async_signals(true);
        pcntl_signal(SIGINT, static function (): never {
            fwrite(STDERR, "\n");
            exit(130);
        });
    }
    shell_exec('stty -echo </dev/tty');
    // Confirm that echo is really off before asking.
    if (preg_match('/(^|\s)-echo(\s|;|$)/', (string) shell_exec('stty -a </dev/tty')) !== 1) {
        fail('terminal echo is still on, so no password was requested');
    }
    fwrite(STDERR, $label . ': ');
    $v = fgets(STDIN);
    $restore();
    fwrite(STDERR, "\n");
    $v = rtrim((string) $v, "\r\n");
    if ($v === '') {
        fail('empty password');
    }
    return $v;
}

function newPassword(): string
{
    $a = promptPassword('Mailbox password');
    $b = promptPassword('Repeat password');
    return hash_equals($a, $b) ? $a : fail('the passwords differ; nothing was changed');
}

/** @return string[] */
function csv(string $v): array
{
    return array_values(array_unique(array_filter(array_map('trim', explode(',', $v)), static fn (string $x): bool => $x !== '')));
}

/** @return string[] */
function checkedActions(string $v): array
{
    $actions = csv($v);
    if (array_intersect($actions, Scopes::RESERVED) !== []) {
        fail('delete does not exist in this version');
    }
    if ($actions === [] || array_diff($actions, Scopes::grantable()) !== []) {
        fail('--actions must be a list of: ' . implode(', ', Scopes::grantable()));
    }
    return $actions;
}

/** @return string[] */
function checkedAccounts(string $v, array $data): array
{
    $accounts = csv($v);
    foreach ($accounts as $a) {
        if (!isset($data['accounts'][$a])) {
            fail('unknown account: ' . show($a));
        }
    }
    return $accounts !== [] ? $accounts : fail('--accounts is required');
}

/** One mailbox, one bot: refuse to give an account to a second token by accident. */
function refuseShared(array $accounts, array $data, string $exceptToken, bool $allowed): void
{
    foreach ($data['tokens'] as $id => $t) {
        $both = array_intersect($accounts, $t['accounts']);
        if (!$allowed && (string) $id !== $exceptToken && $both !== []) {
            fail('token ' . $id . ' (' . show($t['label'] ?? '') . ') already has: ' . implode(', ', $both)
                . '. Each mailbox belongs to one bot; use token:rotate for a new secret, or add --allow-shared');
        }
    }
}

// ---- arguments -------------------------------------------------------------------------

$args = [];
$opts = [];
$known = ['home', 'user', 'label', 'mode', 'accounts', 'actions', 'expires', 'allow-shared'];
foreach (array_slice($argv, 1) as $arg) {
    if (str_starts_with($arg, '--')) {
        [$k, $v] = explode('=', substr($arg, 2), 2) + [1 => ''];
        if (!in_array($k, $known, true)) {
            fail('unknown option. Passwords are never given as options; they are prompted for');
        }
        $opts[$k] = $v;
    } else {
        $args[] = $arg;
    }
}
$cmd = $args[0] ?? '';
$arg = $args[1] ?? null;
$home = rtrim(isset($opts['home']) && $opts['home'] !== '' ? $opts['home'] : dirname(__DIR__), '/');
$file = $home . '/config.php';
$gate = static fn (): LoginGate => new LoginGate(Config::load($file), $home);
$sends = static fn (): SendGate => new SendGate(Config::load($file), $home);
$need = static fn (string $what): string => $arg ?? fail("$what is required");
$data = static function () use ($file): array {
    Config::load($file);            // checks mode and contents
    return (static fn () => require $file)() + ['settings' => [], 'accounts' => [], 'tokens' => []];
};
$needAccount = static function () use ($need, $data): string {
    $id = $need('account id');
    return isset($data()['accounts'][$id]) ? $id : fail('unknown account');
};

try {
    switch ($cmd) {
        case 'init':
            if (realpath($home) === realpath((string) getenv('HOME')) || realpath($home) === '/') {
                fail('the private directory must be a directory of its own, such as ~/mailapi-private');
            }
            foreach (['', '/state', '/state/cache', '/state/tmp', '/logs'] as $d) {
                if (!is_dir($home . $d) && !mkdir($home . $d, 0700, true)) {
                    fail("cannot create $home$d");
                }
                chmod($home . $d, 0700);
            }
            if (is_file($file)) {
                chmod($file, 0600);
                out('config.php already exists: kept, mode set to 600.');
            } else {
                Config::update($file, static fn (array $c): array => $c);
                out("Created $file (mode 600).");
            }
            break;

        case 'check':
            $ok = true;
            $line = static function (string $name, bool $pass, string $note = '') use (&$ok): void {
                $ok = $ok && $pass;
                out(sprintf('%-28s %s%s', $name, $pass ? 'ok' : 'PROBLEM', $note !== '' ? "  ($note)" : ''));
            };
            $line('PHP 8.2 or newer', PHP_VERSION_ID >= 80200, PHP_VERSION);
            $line('imap extension', extension_loaded('imap'), 'command-line PHP; the web PHP can differ, see /v1/health');
            $line('dom extension', class_exists(\DOMDocument::class), 'needed to detect hidden text');
            $line('mbstring extension', function_exists('mb_convert_encoding'));
            $line('config.php valid, mode 600', (static function () use ($file): bool {
                try {
                    Config::load($file);
                    return true;
                } catch (\Throwable) {
                    return false;
                }
            })());
            foreach (['', '/state', '/logs'] as $d) {
                $line(($d ?: 'private directory') . ' mode 700', is_writable($home . $d) && (fileperms($home . $d) & 0077) === 0);
            }
            $line('outside a web root', preg_match('~/(public_html|www|htdocs)(/|$)~', (string) realpath($home)) !== 1);
            exit($ok ? 0 : 1);

        case 'account:list':
            foreach ($data()['accounts'] as $id => $a) {
                out(sprintf('%-20s %-36s mode=%-6s redact=%-3s %s', $id, show($a['username']), $a['credentials'] ?? 'stored',
                    ($a['redact'] ?? true) ? 'on' : 'off', show($a['label'] ?? '')));
            }
            break;

        case 'account:add':
            $id = $need('account id');
            if (preg_match(Config::ACCOUNT_RE, $id) !== 1) {
                fail('account ids use lower-case letters, digits, dot, dash and underscore');
            }
            $user = $opts['user'] ?? '';
            if ($user === '' || strlen($user) > 254 || preg_match('/[\s\x00-\x1f"\\\\]/', $user) === 1) {
                fail('--user=<full email address> is required');
            }
            $mode = $opts['mode'] ?? '';
            if (!in_array($mode, ['client', 'stored'], true)) {
                fail('--mode=client or --mode=stored is required');
            }
            if (isset($data()['accounts'][$id])) {
                fail('that account already exists; use account:passwd or account:mode to change it');
            }
            $entry = ['label' => show($opts['label'] ?? ''), 'username' => $user, 'credentials' => $mode, 'redact' => true];
            if ($mode === 'stored') {
                $entry['password'] = newPassword();
            }
            Config::update($file, static function (array $c) use ($id, $entry): array {
                $c['accounts'][$id] = $entry;
                return $c;
            });
            out("Added account $id. No token can use it until you grant it (token:mint or token:set).");
            break;

        case 'account:mode':
            $id = $needAccount();
            $mode = $args[2] ?? '';
            if (!in_array($mode, ['client', 'stored'], true)) {
                fail('give client or stored');
            }
            $pw = $mode === 'stored' ? newPassword() : null;
            Config::update($file, static function (array $c) use ($id, $mode, $pw): array {
                unset($c['accounts'][$id]['password']);
                $c['accounts'][$id]['credentials'] = $mode;
                if ($pw !== null) {
                    $c['accounts'][$id]['password'] = $pw;
                }
                return $c;
            });
            $gate()->clearFailures($id);
            (new Cache($home . '/state/cache', 0))->forget($id);
            out($mode === 'client'
                ? "$id now needs X-Mailbox-Password with each request. The stored password was deleted."
                : "$id now uses the stored password.");
            break;

        case 'account:limit':
            $id = $needAccount();
            $n = $args[2] ?? '';
            [$min, $max] = Config::RANGES['max_logins_per_account_hour'];
            if ($n !== 'default' && (preg_match('/^\d{1,2}$/D', $n) !== 1 || (int) $n < $min || (int) $n > $max)) {
                fail("give a number from $min to $max, or default");
            }
            Config::update($file, static function (array $c) use ($id, $n): array {
                unset($c['accounts'][$id]['max_logins_hour']);
                if ($n !== 'default') {
                    $c['accounts'][$id]['max_logins_hour'] = (int) $n;
                }
                return $c;
            });
            out("Login limit for $id: $n per hour.");
            break;

        case 'account:passwd':
            $id = $needAccount();
            if (($data()['accounts'][$id]['credentials'] ?? 'stored') === 'client') {
                fail('this account is in client mode: no password is stored. Change it where the bot keeps it');
            }
            $pw = newPassword();
            Config::update($file, static function (array $c) use ($id, $pw): array {
                $c['accounts'][$id]['password'] = $pw;
                return $c;
            });
            $gate()->clearFailures($id);
            out("Password changed for $id.");
            break;

        case 'account:redact':
            $id = $needAccount();
            $on = match ($args[2] ?? '') {
                'on' => true,
                'off' => false,
                default => fail('give on or off'),
            };
            Config::update($file, static function (array $c) use ($id, $on): array {
                $c['accounts'][$id]['redact'] = $on;
                return $c;
            });
            (new Cache($home . '/state/cache', 0))->forget($id);
            out("Redaction for $id is " . ($on ? 'on.' : 'off.'));
            break;

        case 'account:remove':
            $id = $needAccount();
            Config::update($file, static function (array $c) use ($id): array {
                unset($c['accounts'][$id]);
                foreach ($c['tokens'] as &$t) {
                    $t['accounts'] = array_values(array_diff($t['accounts'], [$id]));
                }
                unset($t);
                return $c;
            });
            (new Cache($home . '/state/cache', 0))->forget($id);
            out("Removed account $id.");
            break;

        case 'account:test':
            $id = $needAccount();
            $pw = Config::load($file)->accounts[$id]['password'] ?? Input::checkPassword(promptPassword('Mailbox password (used once, not stored)'));
            $box = $gate()->open($id, $pw, 'INBOX', true, null, 60);      // same limits and failure pause as the API
            $s = $box->status();
            $box->close();
            out("Login works. INBOX has {$s['messages']} messages, {$s['unseen']} unseen.");
            break;

        case 'token:list':
            foreach ($data()['tokens'] as $id => $t) {
                $exp = isset($t['expires']) ? ' expires=' . gmdate('Y-m-d', $t['expires']) . ($t['expires'] <= time() ? ' EXPIRED' : '') : '';
                out(sprintf('%s  %-24s accounts=%s actions=%s%s', $id, show($t['label'] ?? ''), implode(',', $t['accounts']) ?: '-', implode(',', $t['actions']), $exp));
            }
            break;

        case 'token:mint':
            $label = show($need('label'));
            $cur = $data();
            $entry = ['label' => $label, 'hash' => '', 'accounts' => checkedAccounts($opts['accounts'] ?? '', $cur),
                'actions' => checkedActions($opts['actions'] ?? implode(',', Scopes::DEFAULT)), 'created' => gmdate('Y-m-d')];
            refuseShared($entry['accounts'], $cur, '', isset($opts['allow-shared']));
            if (isset($opts['expires'])) {
                $day = (new Input(['expires' => $opts['expires']], ['expires']))->date('expires') ?? fail('--expires needs a date');
                $entry['expires'] = (int) strtotime($day . ' 00:00:00 UTC');
                if ($entry['expires'] <= time()) {
                    fail('--expires must be in the future');
                }
            }
            $new = Auth::mint();
            $entry['hash'] = $new['hash'];
            Config::update($file, static function (array $c) use ($new, $entry): array {
                $c['tokens'][$new['id']] = $entry;
                return $c;
            });
            fwrite(STDERR, "Token {$new['id']} created. It is shown only once; only its hash is stored:\n");
            out($new['token']);
            break;

        case 'token:allow':
        case 'token:deny':
            $id = $need('token id');
            $cur = $data();
            if (!isset($cur['tokens'][$id])) {
                fail('unknown token id (see token:list; give the 12-character id, not the token)');
            }
            $actions = checkedActions($args[2] ?? '');
            $now = $cur['tokens'][$id]['actions'];
            $now = array_values(array_unique($cmd === 'token:allow' ? [...$now, ...$actions] : array_diff($now, $actions)));
            Config::update($file, static function (array $c) use ($id, $now): array {
                $c['tokens'][$id]['actions'] = $now;
                return $c;
            });
            out("Token $id may now: " . (implode(', ', $now) ?: 'nothing') . '.');
            break;

        case 'token:rotate':
            $id = $need('token id');
            if (!isset($data()['tokens'][$id])) {
                fail('unknown token id (see token:list; give the 12-character id, not the token)');
            }
            $new = Auth::mint($id);
            Config::update($file, static function (array $c) use ($id, $new): array {
                $c['tokens'][$id]['hash'] = $new['hash'];
                return $c;
            });
            fwrite(STDERR, "New secret for token $id. The old one no longer works. Shown only once:\n");
            out($new['token']);
            break;

        case 'token:set':
        case 'token:revoke':
            $id = $need('token id');
            $cur = $data();
            if (!isset($cur['tokens'][$id])) {
                fail('unknown token id (see token:list; give the 12-character id, not the token)');
            }
            $set = [];
            if ($cmd === 'token:set') {
                if (isset($opts['accounts'])) {
                    $set['accounts'] = checkedAccounts($opts['accounts'], $cur);
                    refuseShared($set['accounts'], $cur, $id, isset($opts['allow-shared']));
                }
                if (isset($opts['actions'])) {
                    $set['actions'] = checkedActions($opts['actions']);
                }
                if ($set === []) {
                    fail('give --accounts and/or --actions');
                }
            }
            Config::update($file, static function (array $c) use ($id, $set): array {
                if ($set === []) {
                    unset($c['tokens'][$id]);
                } else {
                    $c['tokens'][$id] = $set + $c['tokens'][$id];
                }
                return $c;
            });
            out($set === [] ? "Revoked token $id." : "Updated token $id.");
            break;

        case 'config:show':
            $c = Config::load($file);
            $own = $data()['settings'];
            foreach (array_keys(Config::DEFAULTS) as $k) {
                out(sprintf('%-30s %s%s', $k, json_encode($c->get($k), JSON_UNESCAPED_SLASHES), array_key_exists($k, $own) ? '  (changed)' : ''));
            }
            break;

        case 'config:set':
        case 'config:unset':
            $k = $need('setting name');
            $default = Config::DEFAULTS[$k] ?? fail('unknown setting; see config:show');
            $v = null;
            if ($cmd === 'config:set') {
                $text = $args[2] ?? fail('a value is required');
                $v = match (true) {
                    is_bool($default) => match ($text) {
                        'true' => true,
                        'false' => false,
                        default => fail('use true or false'),
                    },
                    is_int($default) => preg_match('/^\d{1,12}$/D', $text) === 1 ? (int) $text : fail('use a whole number'),
                    is_array($default) => csv($text),
                    default => $text,
                };
                try {
                    Config::checkSetting($k, $v);
                } catch (\InvalidArgumentException) {
                    fail('value not allowed' . (isset(Config::RANGES[$k]) ? ': use ' . implode(' to ', Config::RANGES[$k]) : ''));
                }
            }
            Config::update($file, static function (array $c) use ($k, $v): array {
                if ($v === null) {
                    unset($c['settings'][$k]);
                } else {
                    $c['settings'][$k] = $v;
                }
                return $c;
            });
            out("$k = " . json_encode($v ?? $default, JSON_UNESCAPED_SLASHES));
            break;

        case 'limits:show':
            $c = Config::load($file);
            out(sprintf('%-28s %d of %d logins in the last hour', 'ALL MAILBOXES', $gate()->count('total'), $c->get('max_logins_total_hour')));
            foreach ($c->tokens as $id => $t) {
                out(sprintf('%-28s %d of %d', 'token ' . $id, $gate()->count("token:$id"), $c->maxTokenLogins((string) $id)));
            }
            foreach (array_keys($c->accounts) as $id) {
                out(sprintf('%-28s %d of %d, %d failed', $id, $gate()->count("acct:$id"), $c->maxLogins((string) $id), $gate()->count("fail:$id")));
            }
            out('');
            out('Sends in the last hour (POST /v1/message/send):');
            foreach ($c->tokens as $id => $t) {
                if (in_array('send', $t['actions'], true)) {
                    out(sprintf('%-28s %d of %d', 'token ' . $id, $sends()->count("token:$id"), $c->get('max_sends_per_token_hour')));
                }
            }
            foreach (array_keys($c->accounts) as $id) {
                out(sprintf('%-28s %d of %d, %d SMTP login failures', $id, $sends()->count("acct:$id"), $c->get('max_sends_per_account_hour'), $sends()->failures((string) $id)));
            }
            break;

        case 'limits:reset':
            foreach (['logins', 'rates', 'authfail', 'checked', 'sends', 'sendauth'] as $name) {
                if (is_file("$home/state/$name.json") && !unlink("$home/state/$name.json")) {
                    fail("cannot delete state/$name.json");
                }
            }
            out('All counters are back to zero. Logins and sends made in the last hour are forgotten, so go easy on the mail server.');
            break;

        case 'token:limit':
            $id = $need('token id');
            $n = $args[2] ?? '';
            if (!isset($data()['tokens'][$id])) {
                fail('unknown token id (see token:list; give the 12-character id, not the token)');
            }
            if ($n !== 'default' && (preg_match('/^\d{1,2}$/D', $n) !== 1 || (int) $n < 1 || (int) $n > 29)) {
                fail('give a number from 1 to 29, or default');
            }
            Config::update($file, static function (array $c) use ($id, $n): array {
                unset($c['tokens'][$id]['max_logins_hour']);
                if ($n !== 'default') {
                    $c['tokens'][$id]['max_logins_hour'] = (int) $n;
                }
                return $c;
            });
            out("Login limit for token $id: $n per hour.");
            break;

        case 'cache:sweep':
            (new Cache($home . '/state/cache', Config::load($file)->get('cache_ttl')))->sweep(time());
            break;                      // silent, for cron

        case 'limits:clear-failures':
            $id = $needAccount();
            $gate()->clearFailures($id);
            $sends()->clearFailures($id);
            out("Cleared failed logins and failed SMTP logins for $id.");
            break;

        case 'cache:purge':
            (new Cache($home . '/state/cache', 0))->sweep(time(), true);
            out('Cache emptied.');
            break;

        case '':
        case 'help':
            out(USAGE);
            break;

        default:
            fwrite(STDERR, USAGE);
            fail('unknown command');
    }
} catch (\Throwable $e) {
    fail($e->getMessage());
}
