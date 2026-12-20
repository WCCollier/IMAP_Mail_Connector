<?php
declare(strict_types=1);

namespace MailApi;

/** Request pipeline: HTTPS, route, authentication, rate limit, scope, handler, log. */
final class Kernel
{
    /** path => [methods, handler, scope or null] */
    private const ROUTES = [
        '/v1/accounts' => [['GET'], 'accounts', null],
        '/v1/folders' => [['GET'], 'folders', 'list'],
        '/v1/messages' => [['GET'], 'messages', 'list'],
        '/v1/search' => [['POST'], 'search', 'list'],
        '/v1/digest' => [['GET', 'POST'], 'digest', 'list'],  // POST carries mailbox passwords
        '/v1/message' => [['GET'], 'message', 'read'],
        '/v1/attachment' => [['GET'], 'attachment', 'attachment'],
        '/v1/raw' => [['GET'], 'raw', 'raw'],
        '/v1/message/flags' => [['POST'], 'flags', null],     // scope depends on the flag
        '/v1/message/move' => [['POST'], 'move', 'move'],
        '/v1/message/send' => [['POST'], 'send', 'send'],     // SMTP; needs the account in the allowlist as well
    ];

    private const LIST_PARAMS = ['account', 'folder', 'since', 'unseen', 'limit', 'before_uid', 'after_uid', 'uidvalidity', 'reveal', 'include_unsubscribe'];

    /** Seconds for a whole request. Waiting for the mail server does not count toward PHP's own limit. */
    private const REQUEST_SECONDS = 50;

    private LoginGate $gate;
    private SendGate $sendGate;
    private Outbound $outbound;
    private WindowStore $rates;
    private WindowStore $authFails;
    private WindowStore $checked;
    private Cache $cache;
    private Logger $logger;
    private MessageReader $reader;
    private ?Mailbox $box = null;
    private ?string $tokenId = null;
    private float $deadline = 0.0;
    private bool $logged = false;
    private bool $reveal = false;
    private ?\SensitiveParameterValue $headerPassword = null;
    /** @var array<string,\SensitiveParameterValue> passwords sent with this request, by account */
    private array $passwords = [];
    /** @var array<string,string|int> */
    private array $log = [];

    /**
     * @param string $home private directory holding state/ and logs/
     * @param callable(array,string,bool,int,int):Mailbox|null $opener replaces the real IMAP connection in tests
     * @param Outbound|null $outbound replaces the real SMTP client in tests
     */
    public function __construct(private readonly Config $config, private readonly string $home, ?callable $opener = null, ?Outbound $outbound = null)
    {
        foreach (['/state', '/state/cache', '/state/tmp', '/logs'] as $d) {
            if (!is_dir($home . $d)) {
                @mkdir($home . $d, 0700, true);
            }
        }
        $this->gate = new LoginGate($config, $home, $opener);
        $this->sendGate = new SendGate($config, $home);
        $this->outbound = $outbound ?? new SmtpClient();
        $this->checked = new WindowStore($home . '/state/checked.json');
        $this->rates = new WindowStore($home . '/state/rates.json');
        $this->authFails = new WindowStore($home . '/state/authfail.json');
        $this->cache = new Cache($home . '/state/cache', $config->get('cache_ttl'));
        $this->logger = new Logger($home . '/logs', $config->get('log_max_bytes'), $config->get('log_days'));
        $this->reader = new MessageReader($config);
    }

    /** Entry point for public/index.php. */
    public static function run(string $home): void
    {
        ini_set('error_log', $home . '/logs/php-error.log');    // fatal errors stay out of the web root
        set_error_handler(static fn (): bool => true);      // warnings can contain mail data: never print or log them
        try {
            $kernel = new self(Config::load($home . '/config.php'), $home);
            register_shutdown_function($kernel->logAborted(...));
            $kernel->handle(Request::fromGlobals())->send();
        } catch (\Throwable $e) {
            // Broken config or storage. The message may name paths, so log only the location.
            (new Logger($home . '/logs', 1048576, 14))->write([
                'status' => 500, 'error' => 'startup', 'where' => get_class($e) . '@' . basename($e->getFile()) . ':' . $e->getLine(),
            ]);
            Response::error(new ApiError(500, 'internal_error', 'Internal error.'), '-')->send();
        }
    }

    /** PHP stopped the request (time or memory limit): leave a trace in the log. */
    public function logAborted(): void
    {
        if (!$this->logged && $this->log !== []) {
            $this->logger->write(['error' => 'aborted'] + $this->log + ['status' => 500, 'logins' => $this->gate->attempts]);
        }
    }

    public function handle(Request $r): Response
    {
        $start = hrtime(true);
        $id = bin2hex(random_bytes(6));
        $this->log = ['request_id' => $id, 'endpoint' => 'unknown'];
        $this->logged = false;
        $this->gate->attempts = 0;
        $this->tokenId = null;
        $this->deadline = microtime(true) + self::REQUEST_SECONDS;
        $this->reveal = false;
        $password = $r->takePassword();
        $this->headerPassword = $password === null ? null : new \SensitiveParameterValue($password);
        unset($password);
        try {
            $result = $this->dispatch($r);
            // Only the attachment handler returns a ready Response.
            $response = $result instanceof Response ? $result : new Response(200, $result + ['request_id' => $id]);
        } catch (ApiError $e) {
            $this->log['error'] = $e->errorCode;
            $response = Response::error($e, $id);
        } catch (\Throwable $e) {
            $this->log['error'] = 'internal_error';
            $this->log['where'] = get_class($e) . '@' . basename($e->getFile()) . ':' . $e->getLine();
            $response = Response::error(new ApiError(500, 'internal_error', 'Internal error.'), $id);
        } finally {
            $this->disconnect();
            $this->passwords = [];
            $this->headerPassword = null;
        }
        $this->logger->write($this->log + [
            'status' => $response->status,
            'ms' => intdiv(hrtime(true) - $start, 1000000),
            'logins' => $this->gate->attempts,
        ]);
        $this->logged = true;
        $this->cache->sweep(time());
        return $response;
    }

    private function dispatch(Request $r): array|Response
    {
        if (!$r->isHttps($this->config->get('trusted_proxies'))) {
            // No redirect: the secrets were already sent in clear text and the client must be fixed.
            throw new ApiError(403, 'https_required', 'HTTPS is required. If a token or mailbox password was sent over plain HTTP, change it.');
        }
        if ($r->path === '/v1/health') {
            $this->log['endpoint'] = 'health';
            return $this->health($r);
        }
        $route = self::ROUTES[$r->path] ?? throw new ApiError(404, 'not_found', 'No such endpoint.');
        [$methods, $handler, $scope] = $route;
        $this->log['endpoint'] = $handler;
        if (!in_array($r->method, $methods, true)) {
            throw new ApiError(405, 'method_not_allowed', 'Use ' . implode(' or ', $methods) . ' for this endpoint.');
        }
        $post = $r->method === 'POST';
        $client = $this->authenticate($r);
        if ($scope !== null) {
            $client->requireAction($scope);
        }
        if ($post && $r->query !== []) {
            throw new ApiError(400, 'invalid_parameter', 'Send parameters in the JSON body, not in the URL.');
        }
        $params = $post ? $r->json($handler === 'send' ? 3 * $this->config->get('max_send_bytes') + Request::MAX_BODY : Request::MAX_BODY) : $r->query;
        if ($post && $handler === 'digest') {
            $this->takeDigestPasswords($client, $params);
        }
        return $this->{$handler}($client, $params);
    }

    private function authenticate(Request $r): Client
    {
        try {
            $client = (new Auth($this->config->tokens))->authenticate($r->authorization(), time());
        } catch (ApiError $e) {
            $ip = 'ip:' . substr(hash('sha256', (string) ($r->server['REMOTE_ADDR'] ?? '')), 0, 32);
            $blocked = $this->authFails->hit([[$ip, $this->config->get('auth_failures_per_ip_15min'), 900]], time());
            throw $blocked === null ? $e : new ApiError(429, 'rate_limited', 'Too many failed attempts.', $blocked['retry_after']);
        }
        $this->log['token'] = $client->id;
        $this->tokenId = $client->id;
        $blocked = $this->rates->hit([
            ['m:' . $client->id, $this->config->get('rate_per_minute'), 60],
            ['h:' . $client->id, $this->config->get('rate_per_hour'), 3600],
        ], time());
        if ($blocked !== null) {
            throw new ApiError(429, 'rate_limited', 'Too many requests for this token.', $blocked['retry_after']);
        }
        return $client;
    }

    // ---- connections ------------------------------------------------------------------

    /** Accept a password sent with the request. Only client-mode accounts take one. */
    private function keepPassword(string $account, #[\SensitiveParameter] mixed $password): void
    {
        if (!$this->config->clientMode($account)) {
            throw new ApiError(400, 'password_not_accepted', 'This account uses the password stored on the server. Do not send one.');
        }
        $this->passwords[$account] = new \SensitiveParameterValue(Input::checkPassword($password));
    }

    /** Move "passwords": {"<account id>": "<password>"} out of the digest parameters. */
    private function takeDigestPasswords(Client $client, #[\SensitiveParameter] array &$params): void
    {
        $sent = $params['passwords'] ?? [];
        unset($params['passwords']);
        if (!is_array($sent)) {
            throw new ApiError(400, 'invalid_parameter', 'passwords must be an object of account id and password.');
        }
        foreach ($sent as $id => $password) {
            $id = Input::checkAccount((string) $id);
            $client->requireAccount($id, $this->config->accounts);
            $this->keepPassword($id, $password);
        }
    }

    /** Find the credentials, then log in. The password is dropped as soon as the attempt is over. */
    private function connect(string $account, string $folder, bool $readonly = true): Mailbox
    {
        $this->checkTime();
        $password = $this->credential($account);
        return $this->box = $this->gate->open($account, $password, $folder, $readonly, $this->tokenId, $this->deadline - microtime(true));
    }

    /** The mailbox password: the one sent with this request (client mode) or the stored one. Used once. */
    private function credential(string $account): string
    {
        if ($this->config->clientMode($account)) {
            $sent = $this->passwords[$account] ?? throw new ApiError(400, 'mailbox_password_required',
                'This account needs its mailbox password with every request (see X-Mailbox-Password in the API documentation).');
            $password = $sent->getValue();
            unset($this->passwords[$account], $sent);
            return $password;
        }
        return $this->config->accounts[$account]['password'];
    }

    /** Called between steps that wait for the mail server. */
    private function checkTime(): void
    {
        if (microtime(true) > $this->deadline - 1) {
            throw new ApiError(503, 'time_budget', 'Stopped to stay inside the request time limit. Ask for less, or for one account at a time.');
        }
    }

    private function disconnect(): void
    {
        $box = $this->box;
        $this->box = null;
        try {
            $box?->close();
        } catch (\Throwable) {
            // nothing useful to do
        }
    }

    /**
     * Serve from cache or call $load. The key covers everything that changes the result, including
     * the redaction state. Access checks run before this, so entries can be shared between tokens.
     *
     * Client-mode accounts skip the cache in both directions: each answer is backed by a login
     * made in the same request, and none of their mail is written to disk. Answers given with
     * reveal=1 may hold live codes, so they are not stored either.
     */
    private function cached(string $account, array $key, callable $load): array
    {
        if ($this->config->clientMode($account) || $this->reveal) {
            return $load() + ['cached' => false, 'fetched_at' => gmdate('Y-m-d\TH:i:s\Z')];
        }
        $key = [$key, $this->redact($account), $this->config->get('body_preference'), $this->config->get('max_body_chars'), 2];
        $hit = $this->cache->get($account, $key, time());
        if ($hit !== null) {
            return $hit['data'] + ['cached' => true, 'fetched_at' => gmdate('Y-m-d\TH:i:s\Z', $hit['at'])];
        }
        $data = $load();
        $this->cache->put($account, $key, $data, time());
        return $data + ['cached' => false, 'fetched_at' => gmdate('Y-m-d\TH:i:s\Z')];
    }

    /** Whether to redact this account's mail in this request. */
    private function redact(string $account): bool
    {
        return $this->config->redacts($account) && !$this->reveal;
    }

    private function redactionState(string $account): array
    {
        $on = $this->config->redacts($account);
        return ['configured' => $on, 'revealed' => $on && $this->reveal];
    }

    /** reveal=1 without the scope is an error, so a bot never mistakes redacted text for the original. */
    private function applyReveal(Client $client, Input $in): void
    {
        if ($in->bool('reveal') === true) {
            $client->requireAction(Scopes::REVEAL);
            $this->reveal = true;
            $this->log['reveal'] = 1;
        }
    }

    private function account(Client $client, Input $in): string
    {
        $account = $in->account();
        $client->requireAccount($account, $this->config->accounts);
        $this->log['account'] = $account;
        $this->applyReveal($client, $in);
        if ($this->headerPassword !== null) {
            $this->keepPassword($account, $this->headerPassword->getValue());
            $this->headerPassword = null;
        }
        return $account;
    }

    private static function checkValidity(?int $expected, int $actual): void
    {
        if ($expected !== null && $expected !== $actual) {
            throw new ApiError(409, 'uidvalidity_changed', 'UIDVALIDITY changed: discard stored UIDs for this folder and list it again.');
        }
    }

    /** Combine loader output, cache details and redaction state. */
    private function envelope(array $result, string $account, string $folder): array
    {
        return Envelope::wrap(['account' => $account, 'folder' => $folder] + $result['meta'] + [
            'redaction' => $this->redactionState($account), 'cached' => $result['cached'], 'fetched_at' => $result['fetched_at'],
        ], $result['content']);
    }

    // ---- read endpoints ---------------------------------------------------------------

    /** Without a token this says only that the service answers. */
    private function health(Request $r): array
    {
        if ($r->method !== 'GET') {
            throw new ApiError(405, 'method_not_allowed', 'Use GET for this endpoint.');
        }
        $out = ['ok' => true, 'status' => 'up', 'time' => gmdate('Y-m-d\TH:i:s\Z')];
        if ($r->authorization() === null) {
            return $out;
        }
        $this->authenticate($r);
        return $out + ['checks' => [
            'imap_extension' => extension_loaded('imap'),
            'dom_extension' => class_exists(\DOMDocument::class),
            'mbstring_extension' => function_exists('mb_convert_encoding'),
            'state_writable' => is_writable($this->home . '/state'),
            'logs_writable' => is_writable($this->home . '/logs'),
            'temp_writable' => is_writable($this->home . '/state/tmp'),
            'read_only_mode' => $this->config->get('read_only_mode'),
        ]];
    }

    private function accounts(Client $client, array $params): array
    {
        new Input($params, []);
        $list = [];
        foreach ($client->accounts as $id) {
            if (isset($this->config->accounts[$id])) {
                $a = $this->config->accounts[$id];
                $list[] = [
                    'id' => (string) $id,
                    'label' => (string) ($a['label'] ?? ''),
                    'address' => $a['username'],
                    'credentials' => $this->config->clientMode((string) $id) ? 'client' : 'stored',
                    'redaction' => $this->config->redacts((string) $id),
                    'logins_last_hour' => $this->gate->count("acct:$id"),
                    'max_logins_hour' => $this->config->maxLogins((string) $id),
                ];
            }
        }
        return [
            'ok' => true,
            'token' => ['id' => $client->id, 'label' => $client->label, 'actions' => $client->actions,
                'logins_last_hour' => $this->gate->count('token:' . $client->id), 'max_logins_hour' => $this->config->maxTokenLogins($client->id)],
            'read_only_mode' => $this->config->get('read_only_mode'),
            'all_mailboxes' => [
                'logins_last_hour' => $this->gate->count('total'),
                'max_logins_hour' => $this->config->get('max_logins_total_hour'),
            ],
            'accounts' => $list,
        ];
    }

    private function folders(Client $client, array $params): array
    {
        $in = new Input($params, ['account', 'counts']);
        $account = $this->account($client, $in);
        $counts = $in->bool('counts') ?? false;
        $r = $this->cached($account, ['folders', $counts], fn (): array => ['folders' => $this->connect($account, 'INBOX')->folders($counts)]);
        return ['ok' => true, 'account' => $account] + $r;
    }

    private function messages(Client $client, array $params): array
    {
        return $this->listing($client, new Input($params, self::LIST_PARAMS), null, null, null);
    }

    private function search(Client $client, array $params): array
    {
        $in = new Input($params, [...self::LIST_PARAMS, 'from', 'subject', 'text']);
        return $this->listing($client, $in, $in->search('from'), $in->search('subject'), $in->search('text'));
    }

    private function listing(Client $client, Input $in, ?string $from, ?string $subject, ?string $text): array
    {
        $account = $this->account($client, $in);
        $folder = $in->folder();
        $criteria = Input::criteria($in->date('since'), $in->bool('unseen') ?? false, $from, $subject, $text);
        $limit = $in->limit($this->config->get('list_limit_default'), $this->config->get('list_limit_max'));
        $before = $in->uint32('before_uid');
        $after = $in->uint32('after_uid');
        $validity = $in->uint32('uidvalidity', $before !== null || $after !== null);
        $unsub = $in->bool('include_unsubscribe') ?? false;

        // $unsub is part of the key, so a plain listing and one with unsubscribe headers never share an entry.
        $r = $this->cached($account, ['list', $folder, $criteria, $limit, $before, $after, $unsub], function () use ($account, $folder, $criteria, $limit, $before, $after, $validity, $unsub): array {
            $box = $this->connect($account, $folder);
            $status = $box->status();
            self::checkValidity($validity, $status['uidvalidity']);
            return $this->page($box, $status, $criteria, $limit, $before, $after, $this->redact($account), $unsub);
        });
        self::checkValidity($validity, $r['meta']['uidvalidity']);
        return $this->envelope($r, $account, $folder);
    }

    /** Newest first; next_before_uid continues to older messages. */
    private function page(Mailbox $box, array $status, string $criteria, int $limit, ?int $before, ?int $after, bool $redact, bool $unsubscribe = false): array
    {
        $this->checkTime();
        $uids = array_values(array_filter(
            $box->search($criteria),
            static fn (int $u): bool => ($before === null || $u < $before) && ($after === null || $u > $after),
        ));
        rsort($uids);
        $page = array_slice($uids, 0, $limit);
        $this->checkTime();
        $rows = $box->overview($page);
        $items = [];
        foreach ($page as $uid) {
            if (isset($rows[$uid])) {
                // One header fetch per listed message (at most the page limit); the time check keeps it inside the request budget.
                if ($unsubscribe) {
                    $this->checkTime();
                }
                $items[] = $this->reader->summary($rows[$uid], $redact, $unsubscribe ? $this->reader->unsubscribe($box, $uid) : null);
            }
        }
        return [
            'meta' => [
                'uidvalidity' => $status['uidvalidity'],
                'uidnext' => $status['uidnext'],
                'folder_messages' => $status['messages'],
                'folder_unseen' => $status['unseen'],
                'matched' => count($uids),
                'returned' => count($items),
                'next_before_uid' => count($uids) > count($page) && $page !== [] ? end($page) : null,
            ] + ($unsubscribe ? ['include_unsubscribe' => true] : []),
            'content' => ['messages' => $items],
        ];
    }

    /**
     * INBOX summaries for every permitted account, one login each. One failure does not stop the
     * rest. The mailbox checked longest ago goes first, so a tight budget never skips the same ones.
     */
    private function digest(Client $client, array $params): array
    {
        $in = new Input($params, ['accounts', 'since', 'unseen', 'limit', 'reveal']);
        $ids = $in->accounts();
        foreach ($ids ?? [] as $id) {
            $client->requireAccount($id, $this->config->accounts);
        }
        $ids ??= array_values(array_filter($client->accounts, fn ($a): bool => isset($this->config->accounts[$a])));
        $this->applyReveal($client, $in);
        if ($this->headerPassword !== null) {
            if (count($ids) !== 1) {
                // One header cannot say which mailbox it belongs to; never try it on several.
                throw new ApiError(400, 'invalid_parameter', 'X-Mailbox-Password works only for a single account. Use POST with "passwords".');
            }
            $this->keepPassword($ids[0], $this->headerPassword->getValue());
            $this->headerPassword = null;
        }
        foreach (array_keys($this->passwords) as $id) {
            if (!in_array((string) $id, $ids, true)) {
                throw new ApiError(400, 'invalid_parameter', 'A password was sent for an account that is not part of this digest.');
            }
        }
        $since = $in->date('since') ?? gmdate('Y-m-d', time() - 86400 * $this->config->get('digest_since_days'));
        $criteria = Input::criteria($since, $in->bool('unseen') ?? false);
        $limit = $in->limit($this->config->get('digest_limit_default'), $this->config->get('digest_limit_max'));
        $this->deadline = microtime(true) + $this->config->get('digest_time_budget');
        $this->log['account'] = implode(',', $ids);
        $last = $this->checked->latest(time());
        usort($ids, static fn ($a, $b): int => ($last["a:$a"] ?? 0) <=> ($last["a:$b"] ?? 0));

        $meta = [];
        $content = [];
        $failed = 0;
        foreach ($ids as $id) {
            $id = (string) $id;
            try {
                $r = $this->cached($id, ['digest', $criteria, $limit], function () use ($id, $criteria, $limit): array {
                    $box = $this->connect($id, 'INBOX');
                    return $this->page($box, $box->status(), $criteria, $limit, null, null, $this->redact($id));
                });
                $this->checked->touch("a:$id", 30 * 86400, time());
                $meta[] = ['account' => $id, 'ok' => true, 'folder' => 'INBOX'] + $r['meta']
                    + ['redaction' => $this->redactionState($id), 'cached' => $r['cached'], 'fetched_at' => $r['fetched_at']];
                $content[] = ['account' => $id, 'messages' => $r['content']['messages']];
            } catch (ApiError $e) {
                $failed++;
                if (!in_array($e->errorCode, ['login_budget_exhausted', 'time_budget', 'mailbox_password_required'], true)) {
                    $this->checked->touch("a:$id", 30 * 86400, time());     // tried: a broken mailbox must not stay first
                }
                $meta[] = ['account' => $id, 'ok' => false, 'error' => $e->toArray()];
            } catch (\Throwable) {
                $failed++;
                $meta[] = ['account' => $id, 'ok' => false, 'error' => ['code' => 'internal_error', 'message' => 'Internal error.']];
            } finally {
                $this->disconnect();
            }
        }
        if ($failed > 0) {
            $this->log['error'] = "partial:$failed";
        }
        return Envelope::wrap(['since' => $since, 'complete' => $failed === 0, 'accounts' => $meta], ['accounts' => $content]);
    }

    private function message(Client $client, array $params): array
    {
        $in = new Input($params, ['account', 'folder', 'uid', 'uidvalidity', 'reveal']);
        $account = $this->account($client, $in);
        $folder = $in->folder();
        $uids = $in->uids($this->config->get('max_uids_per_read'));
        $validity = $in->uint32('uidvalidity');

        $r = $this->cached($account, ['message', $folder, $uids], function () use ($account, $folder, $uids, $validity): array {
            $box = $this->connect($account, $folder);
            $status = $box->status();
            self::checkValidity($validity, $status['uidvalidity']);
            $rows = $box->overview($uids);
            $items = [];
            $skipped = [];
            $failed = [];
            $stop = microtime(true) + $this->config->get('max_read_seconds');
            foreach ($uids as $uid) {
                if (!isset($rows[$uid])) {
                    continue;
                }
                if (microtime(true) > $stop) {
                    $skipped[] = $uid;
                    continue;
                }
                try {
                    $items[] = $this->reader->message($box, $rows[$uid], $this->redact($account));
                } catch (ApiError $e) {
                    throw $e;                       // the connection is in trouble, not this message
                } catch (\Throwable $e) {
                    $failed[] = $uid;               // one broken message must not spoil the others
                    $this->log['error'] = 'message_failed';
                    $this->log['where'] = get_class($e) . '@' . basename($e->getFile()) . ':' . $e->getLine();
                }
            }
            return [
                'meta' => ['uidvalidity' => $status['uidvalidity'], 'returned' => count($items), 'missing_uids' => array_values(array_diff($uids, array_keys($rows))),
                    'skipped_uids' => $skipped, 'failed_uids' => $failed],
                'content' => ['messages' => $items],
            ];
        });
        self::checkValidity($validity, $r['meta']['uidvalidity']);
        if (count($r['meta']['missing_uids']) === count($uids)) {
            throw new ApiError(404, 'message_not_found', 'No such message in this folder.');
        }
        return $this->envelope($r, $account, $folder);
    }

    /** Open the folder and return [mailbox, overview row, uidvalidity] for one UID. Never cached. */
    private function single(string $account, Input $in, bool $readonly): array
    {
        $uid = $in->uint32('uid', true);
        $validity = $in->uint32('uidvalidity', !$readonly);     // writes must name the UIDVALIDITY they mean
        $box = $this->connect($account, $in->folder(), $readonly);
        $status = $box->status();
        self::checkValidity($validity, $status['uidvalidity']);
        $row = $box->overview([$uid])[$uid] ?? throw new ApiError(404, 'message_not_found', 'No such message in this folder.');
        return [$box, $row, $status['uidvalidity']];
    }

    /** The IMAP connection is closed before the client starts to receive the file. */
    private function attachment(Client $client, array $params): Response
    {
        $in = new Input($params, ['account', 'folder', 'uid', 'uidvalidity', 'part', 'format', 'reveal']);
        $account = $this->account($client, $in);
        $part = $in->part();
        $binary = $in->choice('format', ['json', 'binary']) === 'binary';
        [$box, $row, $validity] = $this->single($account, $in, true);
        $a = $this->reader->attachment($box, $row, $part, $this->redact($account), $this->home . '/state/tmp');
        $this->disconnect();
        $metadata = ['account' => $account, 'folder' => $in->folder(), 'uidvalidity' => $validity] + $a['meta']
            + ['redaction' => $this->redactionState($account), 'request_id' => $this->log['request_id']];
        return new Response(200, Envelope::wrap($metadata, $a['content']), $a['stream'], $binary);
    }

    private function raw(Client $client, array $params): array
    {
        $in = new Input($params, ['account', 'folder', 'uid', 'uidvalidity', 'reveal']);
        $account = $this->account($client, $in);
        if ($this->redact($account)) {
            throw new ApiError(403, 'blocked_by_redaction', 'Raw source cannot be redacted. It needs reveal=1 and the reveal_sensitive scope.');
        }
        [$box, $row, $validity] = $this->single($account, $in, true);
        if ($row['size'] > $this->config->get('max_raw_bytes')) {
            throw new ApiError(413, 'too_large', 'Message exceeds the configured size limit.');
        }
        $raw = $box->raw($row['uid']);
        return Envelope::wrap(
            ['account' => $account, 'folder' => $in->folder(), 'uidvalidity' => $validity, 'uid' => $row['uid'], 'bytes' => strlen($raw), 'sanitized' => false,
                'redaction' => $this->redactionState($account)],
            ['raw_base64' => base64_encode($raw)],
        );
    }

    // ---- write endpoints (a token needs the matching scope; none has it by default) ------------

    private function requireWrites(): void
    {
        if ($this->config->get('read_only_mode') !== false) {
            throw new ApiError(403, 'read_only_mode', 'The server is in read-only mode.');
        }
    }

    /**
     * Send one message from the account's own address. Order: scope (dispatch), read_only_mode, account
     * allowlist, field validation, mailbox password, then the send gate (pause, budgets) and SMTP.
     * Logged: token, account, recipient count, generated Message-ID and the outcome; never addresses,
     * subject, body, password or token.
     */
    private function send(Client $client, array $params): array
    {
        $this->requireWrites();
        $account = SendRequest::account($params);
        $client->requireAccount($account, $this->config->accounts);
        $this->log['account'] = $account;
        unset($params['account']);
        if ($this->headerPassword !== null) {
            $this->keepPassword($account, $this->headerPassword->getValue());
            $this->headerPassword = null;
        }
        $request = SendRequest::parse($params, $this->config->get('max_recipients'), $this->config->get('max_send_bytes'));
        $from = $this->config->accounts[$account]['username'];
        $now = time();
        $built = MessageBuilder::build($request, $from, $now);
        $recipients = $request->envelope();
        $this->log['rcpts'] = count($recipients);
        $this->log['message_id'] = $built['message_id'];
        $password = $this->credential($account);
        if (preg_match('/[\x00-\x1f\x7f]/', $password . $from) === 1 || $password === '') {
            throw new ApiError(500, 'internal_error', 'Internal error.');
        }
        $this->checkTime();
        $conn = $this->config->smtp($account);
        $this->sendGate->run($account, $client->id, fn () => $this->outbound->send(
            $conn, $from, $password, $from, $recipients, $built['message'], $this->deadline - 1.0));
        return [
            'ok' => true,
            'message_id' => $built['message_id'],
            'from' => $from,
            'accepted' => $recipients,
            'sent_at' => gmdate('Y-m-d\TH:i:s\Z', $now),
        ];
    }

    private function flags(Client $client, array $params): array
    {
        $in = new Input($params, ['account', 'folder', 'uid', 'uidvalidity', 'seen', 'flagged']);
        $changes = array_filter(['seen' => $in->bool('seen'), 'flagged' => $in->bool('flagged')], static fn (?bool $v): bool => $v !== null);
        if ($changes === []) {
            throw new ApiError(400, 'invalid_parameter', 'Give seen and/or flagged.');
        }
        foreach (array_keys($changes) as $name) {
            $client->requireAction($name === 'seen' ? 'seen' : 'flag');
        }
        $this->requireWrites();
        $account = $this->account($client, $in);
        [$box, $row, $validity] = $this->single($account, $in, false);
        foreach ($changes as $name => $on) {
            $box->setFlag($row['uid'], $name === 'seen' ? '\\Seen' : '\\Flagged', $on);
        }
        $this->cache->forget($account);
        return ['ok' => true, 'account' => $account, 'folder' => $in->folder(), 'uidvalidity' => $validity, 'uid' => $row['uid'], 'changed' => $changes];
    }

    private function move(Client $client, array $params): array
    {
        $this->requireWrites();
        $in = new Input($params, ['account', 'folder', 'uid', 'uids', 'uidvalidity', 'to'], ['uids']);
        $uids = null;
        if ($in->has('uids')) {
            if ($in->has('uid')) {
                throw new ApiError(400, 'invalid_parameter', 'Give either uid or uids, not both.');
            }
            $uids = $in->uidArray('uids', $this->config->get('max_uids_per_move'));
        }
        $account = $this->account($client, $in);
        $from = $in->folder();
        $to = $in->folder('to', null);
        if ($to === $from) {
            throw new ApiError(400, 'invalid_parameter', 'Source and destination are the same folder.');
        }
        $lower = static fn (string $s): string => function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $levels = array_map($lower, preg_split('~[./]~', $to) ?: []);
        if (array_intersect($levels, array_map($lower, $this->config->get('move_denied_folders'))) !== []) {
            // These folders are often emptied automatically, which would turn a move into a delete.
            throw new ApiError(403, 'destination_denied', 'Moving to that folder is not allowed.');
        }
        if ($uids !== null) {
            return $this->moveBatch($account, $in, $from, $to, $uids);
        }
        [$box, $row, $validity] = $this->single($account, $in, false);
        $this->requireDestination($box, $to);
        $box->move($row['uid'], $to);
        $this->cache->forget($account);
        // Like the batch: moved:true only if the server no longer lists the UID in the source.
        if (isset($box->overview([$row['uid']])[$row['uid']])) {
            throw new ApiError(409, 'move_incomplete',
                'The message is still in the source folder after the move. A copy may exist in the destination; check both folders before trying again.');
        }
        return ['ok' => true, 'account' => $account, 'from' => $from, 'to' => $to, 'uidvalidity' => $validity, 'uid' => $row['uid'], 'moved' => true];
    }

    /** Folders are never created by the API: the destination must exist and be selectable. */
    private function requireDestination(Mailbox $box, string $to): void
    {
        $names = array_column(array_filter($box->folders(false), static fn (array $f): bool => $f['selectable']), 'name');
        if (!in_array($to, $names, true)) {
            throw new ApiError(404, 'folder_not_found', 'No such destination folder.');
        }
    }

    /** Seconds kept at the end of the request for verifying a batch and answering. */
    private const MOVE_RESERVE_SECONDS = 4;

    /**
     * Move several messages with one login. Nothing changes until UIDVALIDITY, the destination and the
     * "no message marked deleted" check have passed. Then messages go one at a time (ImapMailbox::move
     * re-checks before each EXPUNGE). A stop part way leaves the rest in `failed`. At the end the source
     * folder is asked which UIDs are still there, and only UIDs confirmed gone are reported as moved.
     * @param int[] $uids
     */
    private function moveBatch(string $account, Input $in, string $from, string $to, array $uids): array
    {
        $validity = $in->uint32('uidvalidity', true);       // a batch must name the generation it means
        $box = $this->connect($account, $from, false);
        $status = $box->status();
        self::checkValidity($validity, $status['uidvalidity']);
        $this->requireDestination($box, $to);
        $rows = $box->overview($uids);
        $present = array_values(array_filter($uids, static fn (int $u): bool => isset($rows[$u])));
        $missing = array_values(array_filter($uids, static fn (int $u): bool => !isset($rows[$u])));
        if ($present !== [] && $box->search('DELETED') !== []) {
            throw new ApiError(409, 'folder_has_deleted_messages',
                'The folder holds messages marked deleted but not yet expunged. Moving would remove them permanently, so nothing was moved.');
        }

        /** @var array<int,string> $failures uid => reason */
        $failures = [];
        $attempted = [];
        $stop = null;
        foreach ($present as $uid) {
            if ($stop === null && microtime(true) > $this->deadline - self::MOVE_RESERVE_SECONDS) {
                $stop = 'time_budget';
            }
            if ($stop !== null) {
                $failures[$uid] = 'not_attempted_' . $stop;
                continue;
            }
            try {
                $box->move($uid, $to);
                $attempted[] = $uid;
            } catch (ApiError $e) {
                if ($e->errorCode === 'message_not_found') {
                    $missing[] = $uid;                      // removed by someone else since the check above
                    continue;
                }
                $stop = $e->errorCode;
                $failures[$uid] = $e->errorCode;
                if ($e->errorCode === 'move_incomplete') {
                    $attempted[] = $uid;                    // copied; the verification below sees it still in the source
                }
            } catch (\Throwable $e) {
                $stop = 'internal_error';
                $failures[$uid] = 'internal_error';
                $this->log['where'] = get_class($e) . '@' . basename($e->getFile()) . ':' . $e->getLine();
            }
        }

        // Ask the server what is really gone. A UID that is still there is not "moved", whatever the steps said.
        $moved = [];
        if ($attempted !== []) {
            try {
                $still = $box->overview($attempted);
                foreach ($attempted as $uid) {
                    if (isset($still[$uid])) {
                        $failures[$uid] ??= 'still_in_source';
                    } else {
                        $moved[] = $uid;
                        unset($failures[$uid]);             // copied and gone from the source after all
                    }
                }
            } catch (\Throwable) {
                foreach ($attempted as $uid) {
                    $failures[$uid] ??= 'unverified';
                }
            }
        }
        $this->cache->forget($account);

        $failed = array_values(array_filter($uids, static fn (int $u): bool => isset($failures[$u])));
        $failureList = array_map(static fn (int $u): array => ['uid' => $u, 'reason' => $failures[$u]], $failed);
        if ($failed !== []) {
            $this->log['error'] = 'partial:' . count($failed);
        }
        $this->log['batch'] = count($uids);
        return [
            'ok' => $failed === [],
            'complete' => $failed === [],
            'account' => $account, 'from' => $from, 'to' => $to, 'uidvalidity' => $status['uidvalidity'],
            'moved' => $moved,
            'missing' => array_values(array_intersect($uids, $missing)),
            'failed' => $failed,
            'failures' => $failureList,
            'stopped' => $stop,
            'counts' => ['requested' => count($uids), 'moved' => count($moved), 'missing' => count(array_unique($missing)), 'failed' => count($failed)],
        ];
    }
}
