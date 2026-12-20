<?php
declare(strict_types=1);

namespace MailApi;

/**
 * The seam for sending mail: POST /v1/message/send hands a finished message to an implementation of
 * this interface. SmtpClient is the real one; tests use fakes.
 *
 * Design (decided by the owner): direct, scoped sending. There is no queue.
 *   1. Scope: the token needs 'send' (never in Scopes::DEFAULT; granted only with
 *      `php bin/mailapi-admin.php token:allow <id> send`) and the account must be in its allowlist.
 *   2. Switch: read_only_mode refuses every send, like every other write.
 *   3. Identity: the sender is always accounts[<id>]['username']. A client cannot choose it.
 *   4. Limits: hourly send counters per mailbox and per token (state/sends.json), a recipient and size
 *      limit, and a pause after repeated SMTP password rejections (state/sendauth.json).
 *   5. Human approval is NOT enforced here. It is the calling bot's job to obtain approval before it
 *      calls this endpoint. An agent that can read untrusted mail and send without that approval
 *      can be used to leak the mailbox; see SECURITY.md before granting 'send'.
 *
 * Implementations must throw ApiError with a safe message (never server banners, addresses or secrets).
 */
interface Outbound
{
    /**
     * Deliver one message and return only after the server accepted it for every recipient.
     *
     * @param array{host:string,port:int,timeout:int,verify:bool,helo:string} $conn from Config::smtp()
     * @param string $username SMTP login name (the mailbox address)
     * @param string $from envelope sender
     * @param string[] $recipients envelope recipients (to, cc and bcc), unique
     * @param string $message complete RFC 5322 message with CRLF line endings, without dot-stuffing
     * @param float $deadline microtime() after which the transaction must stop
     * @throws ApiError
     */
    public function send(array $conn, string $username, #[\SensitiveParameter] string $password, string $from, array $recipients, string $message, float $deadline): void;
}
