<?php
declare(strict_types=1);

namespace MailApi;

/**
 * The only way to open a mailbox, for the API and the admin tool alike. It enforces the hourly
 * login budgets (per mailbox, per token, in total) and the pause after rejected passwords.
 */
final class LoginGate
{
    public const HOUR = 3600;
    private WindowStore $store;
    /** @var callable(array,string,bool,int,int):Mailbox */
    private $opener;
    /** Logins attempted through this object. */
    public int $attempts = 0;

    /** @param callable(array,string,bool,int,int):Mailbox|null $opener replaces the real connection in tests */
    public function __construct(private readonly Config $config, private readonly string $home, ?callable $opener = null)
    {
        $this->store = new WindowStore($home . '/state/logins.json');
        $this->opener = $opener ?? static fn (#[\SensitiveParameter] array $acct, string $folder, bool $readonly, int $open, int $read): Mailbox
            => ImapMailbox::open($acct['server'] ?? $config->get('imap_server'), $acct['username'], $acct['password'], $folder, $readonly, $open, $read);
    }

    /**
     * @param string $password the stored one or the one sent with the request
     * @param string|null $token token id; null for the admin tool
     * @param float $seconds time left for the request, which also limits the IMAP timeouts
     */
    public function open(string $account, #[\SensitiveParameter] string $password, string $folder, bool $readonly, ?string $token, float $seconds): Mailbox
    {
        // One login at a time per mailbox: parallel guesses cannot slip past the failure pause.
        $lock = fopen($this->home . '/state/login-' . hash('sha256', $account) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('state not writable');
        }
        try {
            $this->reserve($account, $token);
            $this->attempts++;
            $limit = static fn (int $setting): int => max(1, min($setting, (int) $seconds));
            return ($this->opener)(['password' => $password] + $this->config->accounts[$account], $folder, $readonly,
                $limit($this->config->get('imap_open_timeout')), $limit($this->config->get('imap_read_timeout')));
        } catch (ApiError $e) {
            if ($e->errorCode === 'mailbox_auth_failed') {
                $this->store->hit([["fail:$account", PHP_INT_MAX, self::HOUR]], time());
            }
            throw $e;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    private function reserve(string $account, ?string $token): void
    {
        $blocked = $this->store->peek([["fail:$account", $this->config->get('max_auth_failures_hour'), self::HOUR]], time());
        if ($blocked !== null) {
            throw new ApiError(503, 'mailbox_auth_suspended',
                'Logins for this mailbox are paused after repeated authentication failures.', $blocked['retry_after']);
        }
        $rules = [
            ["acct:$account", $this->config->maxLogins($account), self::HOUR],
            ['total', $this->config->get('max_logins_total_hour'), self::HOUR],
        ];
        if ($token !== null) {
            $rules[] = ["token:$token", $this->config->maxTokenLogins($token), self::HOUR];
        }
        $blocked = $this->store->hit($rules, time());
        if ($blocked !== null) {
            throw new ApiError(429, 'login_budget_exhausted', match (true) {
                $blocked['key'] === 'total' => 'The hourly mail login budget for the whole hosting account is used up.',
                str_starts_with($blocked['key'], 'token:') => 'The hourly mail login budget for this token is used up.',
                default => 'The hourly mail login budget for this mailbox is used up.',
            }, $blocked['retry_after']);
        }
    }

    /** @param string $key acct:<id>, token:<id>, fail:<id> or total */
    public function count(string $key): int
    {
        return $this->store->count($key, self::HOUR, time());
    }

    public function clearFailures(string $account): void
    {
        $this->store->reset("fail:$account", time());
    }
}
