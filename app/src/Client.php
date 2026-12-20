<?php
declare(strict_types=1);

namespace MailApi;

/** An authenticated token with its allowlists. */
final class Client
{
    /** @param string[] $accounts @param string[] $actions */
    public function __construct(
        public readonly string $id,
        public readonly string $label,
        public readonly array $accounts,
        public readonly array $actions,
    ) {
    }

    public function requireAction(string $action): void
    {
        if (!in_array($action, $this->actions, true)) {
            throw new ApiError(403, 'scope_denied', 'This token does not have the required scope.');
        }
    }

    /** Same answer for "does not exist" and "not yours", so account ids cannot be probed. */
    public function requireAccount(string $account, array $configured): void
    {
        if (!in_array($account, $this->accounts, true) || !isset($configured[$account])) {
            throw new ApiError(403, 'account_denied', 'This token has no access to that account.');
        }
    }
}
