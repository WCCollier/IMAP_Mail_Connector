<?php
declare(strict_types=1);

namespace MailApi;

/**
 * Hourly send budgets and the pause after SMTP password rejections, persisted like LoginGate's counters
 * (WindowStore: flock plus atomic rename, failing closed on any storage problem).
 *
 *  state/sends.json     acct:<id> and token:<id>: one entry per attempt, recorded BEFORE connecting.
 *                       A failed send still counts: the server may have accepted part of it, and a fixed
 *                       cost per attempt keeps a looping bot from hammering the mail server.
 *                       Requests refused by validation or access checks never reach this point.
 *  state/sendauth.json  fail:<id>: SMTP password rejections (smtp_auth_failed) in the last hour.
 *
 * One send at a time per mailbox: parallel requests cannot slip past the pause or the budget.
 */
final class SendGate
{
    public const HOUR = 3600;
    private WindowStore $sends;
    private WindowStore $fails;

    public function __construct(private readonly Config $config, private readonly string $home)
    {
        $this->sends = new WindowStore($home . '/state/sends.json');
        $this->fails = new WindowStore($home . '/state/sendauth.json');
    }

    /**
     * @template T
     * @param callable():T $send
     * @return T
     */
    public function run(string $account, string $token, callable $send): mixed
    {
        $lock = @fopen($this->home . '/state/send-' . hash('sha256', $account) . '.lock', 'c');
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new \RuntimeException('state not writable');
        }
        try {
            $blocked = $this->fails->peek([["fail:$account", $this->config->get('max_send_auth_failures_hour'), self::HOUR]], time());
            if ($blocked !== null) {
                throw new ApiError(503, 'smtp_auth_suspended',
                    'Sending from this mailbox is paused after repeated SMTP authentication failures.', $blocked['retry_after']);
            }
            $blocked = $this->sends->hit([
                ["acct:$account", $this->config->get('max_sends_per_account_hour'), self::HOUR],
                ["token:$token", $this->config->get('max_sends_per_token_hour'), self::HOUR],
            ], time());
            if ($blocked !== null) {
                throw new ApiError(429, 'send_budget_exhausted', str_starts_with($blocked['key'], 'token:')
                    ? 'The hourly send limit for this token is used up.'
                    : 'The hourly send limit for this mailbox is used up.', $blocked['retry_after']);
            }
            try {
                return $send();
            } catch (ApiError $e) {
                if ($e->errorCode === 'smtp_auth_failed') {
                    $this->fails->hit([["fail:$account", PHP_INT_MAX, self::HOUR]], time());
                }
                throw $e;
            }
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param string $key acct:<id>, token:<id> */
    public function count(string $key): int
    {
        return $this->sends->count($key, self::HOUR, time());
    }

    public function failures(string $account): int
    {
        return $this->fails->count("fail:$account", self::HOUR, time());
    }

    public function clearFailures(string $account): void
    {
        $this->fails->reset("fail:$account", time());
    }
}
