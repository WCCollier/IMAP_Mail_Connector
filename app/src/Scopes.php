<?php
declare(strict_types=1);

namespace MailApi;

final class Scopes
{
    public const READ = ['list', 'read', 'attachment', 'raw'];
    /**
     * Never granted by default. Enable per token: php bin/mailapi-admin.php token:allow <id> seen,flag,move
     * 'send' (POST /v1/message/send) is the only action that leaves the mailbox: it sends mail from the
     * account's own address over SMTP. It is never in DEFAULT and needs the account in the token's allowlist.
     */
    public const WRITE = ['seen', 'flag', 'move', 'send'];
    /** Permits reveal=1, which turns redaction off for one request. */
    public const REVEAL = 'reveal_sensitive';
    /** Not implemented; cannot be granted. Permanent delete and EXPUNGE stay impossible through the API. */
    public const RESERVED = ['delete'];
    /** What token:mint grants when --actions is not given. */
    public const DEFAULT = ['list', 'read'];

    /** @return string[] */
    public static function grantable(): array
    {
        return [...self::READ, ...self::WRITE, self::REVEAL];
    }
}
