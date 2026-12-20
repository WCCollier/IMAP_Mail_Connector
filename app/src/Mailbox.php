<?php
declare(strict_types=1);

namespace MailApi;

/** One open IMAP connection on one folder. Folder names are UTF-8 at this boundary. */
interface Mailbox
{
    /** @return array{uidvalidity:int,uidnext:int,messages:int,unseen:int} */
    public function status(): array;

    /** @return list<array<string,mixed>> */
    public function folders(bool $counts): array;

    /** @return int[] matching UIDs, any order */
    public function search(string $criteria): array;

    /** @param int[] $uids @return array<int,array> keyed by UID; missing messages are left out */
    public function overview(array $uids): array;

    public function header(int $uid): string;

    public function structure(int $uid): array;

    public function part(int $uid, string $section): string;

    /**
     * Write one part, still transfer-encoded, to a stream without loading it into memory.
     * @param resource $stream
     */
    public function savePart(int $uid, string $section, $stream): void;

    public function raw(int $uid): string;

    public function setFlag(int $uid, string $flag, bool $on): void;

    public function move(int $uid, string $toFolder): void;

    public function close(): void;
}
