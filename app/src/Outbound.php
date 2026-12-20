<?php
declare(strict_types=1);

namespace MailApi;

/**
 * SEAM FOR A FUTURE VERSION. Nothing implements or calls this in v1.
 *
 * If sending is added, keep three independent gates:
 *   1. the 'send' scope (today in Scopes::RESERVED, so it cannot be minted);
 *   2. a separate global setting, off by default;
 *   3. human approval: the API only QUEUES a draft. A person releases it through a
 *      channel no API token can reach (for example the admin CLI).
 * The API process must never call release() itself.
 */
interface Outbound
{
    /** Store a draft for review and return its id. Must not send anything. */
    public function queueDraft(string $tokenId, string $account, array $draft): string;

    /** Called only from the human-operated channel. */
    public function release(string $draftId, string $approvedBy): void;
}
