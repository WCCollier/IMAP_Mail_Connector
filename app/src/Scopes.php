<?php
declare(strict_types=1);

namespace MailApi;

final class Scopes
{
    public const READ = ['list', 'read', 'attachment', 'raw'];
    /** Never granted by default. Enable per token: php bin/mailapi-admin.php token:allow <id> seen,flag,move */
    public const WRITE = ['seen', 'flag', 'move'];
    /** Permits reveal=1, which turns redaction off for one request. */
    public const REVEAL = 'reveal_sensitive';
    /** Not implemented in v1; cannot be granted. See Outbound.php for the send seam. */
    public const RESERVED = ['send', 'delete'];
    /** What token:mint grants when --actions is not given. */
    public const DEFAULT = ['list', 'read'];

    /** @return string[] */
    public static function grantable(): array
    {
        return [...self::READ, ...self::WRITE, self::REVEAL];
    }
}
