<?php
declare(strict_types=1);

use MailApi\ApiError;
use MailApi\Mailbox;

/** In-memory mailbox. Records every call that could change something. */
final class FakeMailbox implements Mailbox
{
    /** @var string[] */
    public array $calls = [];
    public bool $closed = false;
    public int $uidvalidity = 777;
    public ?string $lastCriteria = null;
    /** @var int[] UIDs whose headers were fetched (header() never sets \Seen) */
    public array $headerFetches = [];
    /** @var int[] UIDs whose body parts were fetched */
    public array $bodyFetches = [];
    /** How many times search() ran. */
    public int $searches = 0;
    /** When true, move() removes the message from the source, as a real move does. */
    public bool $removeOnMove = false;
    /** @var array<int,ApiError> uid => error thrown by move() for that UID */
    public array $moveErrors = [];
    /** @var int[] UIDs that stay in the source although move() returned normally */
    public array $stuck = [];
    /** @var array<int,callable> uid => callback run just before that UID is moved (another client at work) */
    public array $beforeMove = [];
    /** Set to make overview() fail, like a dropped connection during verification. */
    public ?ApiError $overviewError = null;
    private int $overviewCalls = 0;
    /** The overview call number (1-based) that fails with $overviewError; 0 means none. */
    public int $overviewFailsAt = 0;

    /** @param array<int,array> $messages uid => ['ov'=>..., 'header'=>..., 'structure'=>..., 'parts'=>[section=>bytes]] */
    public function __construct(public array $messages)
    {
    }

    public static function text(string $type, string $subtype, string $body, string $encoding = 'none', array $extra = []): array
    {
        return $extra + ['type' => $type, 'subtype' => $subtype, 'encoding' => $encoding, 'bytes' => strlen($body),
            'params' => ['charset' => 'utf-8'], 'disposition' => '', 'dparams' => [], 'parts' => []];
    }

    public static function multi(string $subtype, array $parts): array
    {
        return ['parts' => $parts] + self::text('multipart', $subtype, '');
    }

    public static function message(int $uid, string $subject, array $structure, array $parts, array $ov = []): array
    {
        return [
            'ov' => $ov + ['uid' => $uid, 'from' => 'Sender <s@example.com>', 'to' => 'me@example.org', 'subject' => $subject,
                'date' => 'Wed, 16 Dec 2026 10:00:00 +0000', 'udate' => 1797415200, 'size' => 1000,
                'seen' => false, 'flagged' => false, 'answered' => false, 'deleted' => false],
            'header' => "From: Sender <s@example.com>\r\nTo: me@example.org\r\nSubject: $subject\r\n\r\n",
            'structure' => $structure,
            'parts' => $parts,
        ];
    }

    public function status(): array
    {
        return ['uidvalidity' => $this->uidvalidity, 'uidnext' => 100, 'messages' => count($this->messages), 'unseen' => 1];
    }

    public function folders(bool $counts): array
    {
        return array_map(static fn (string $n): array => ['name' => $n, 'delimiter' => '.', 'selectable' => $n !== 'INBOX.Parent'],
            ['INBOX', 'INBOX.Archive', 'INBOX.CleanupReview', 'INBOX.Parent', 'INBOX.Trash']);
    }

    public function search(string $criteria): array
    {
        $this->searches++;
        if ($criteria === 'DELETED') {
            return array_keys(array_filter($this->messages, static fn (array $m): bool => $m['ov']['deleted']));
        }
        $this->lastCriteria = $criteria;
        return array_keys($this->messages);
    }

    public function overview(array $uids): array
    {
        if ($this->overviewError !== null && ++$this->overviewCalls === $this->overviewFailsAt) {
            throw $this->overviewError;
        }
        return array_map(static fn (array $m): array => $m['ov'], array_intersect_key($this->messages, array_flip($uids)));
    }

    public function header(int $uid): string
    {
        $this->headerFetches[] = $uid;
        if (!isset($this->messages[$uid])) {
            throw new ApiError(404, 'message_not_found', 'No such message in this folder.');
        }
        return $this->messages[$uid]['header'];
    }

    public function structure(int $uid): array
    {
        return $this->messages[$uid]['structure'];
    }

    public function part(int $uid, string $section): string
    {
        $this->bodyFetches[] = $uid;
        return $this->messages[$uid]['parts'][$section] ?? throw new ApiError(502, 'mailbox_error', 'no part');
    }

    /** A part may be a string or a callable that writes to the stream itself. */
    public function savePart(int $uid, string $section, $stream): void
    {
        $p = $this->messages[$uid]['parts'][$section];
        is_callable($p) ? $p($stream) : fwrite($stream, $p);
    }

    public function raw(int $uid): string
    {
        return $this->header($uid) . 'raw body';
    }

    public function setFlag(int $uid, string $flag, bool $on): void
    {
        $this->calls[] = "flag $uid $flag " . ($on ? 'on' : 'off');
    }

    /** Mirrors ImapMailbox::move(): refuses while any message in the folder is marked deleted. */
    public function move(int $uid, string $toFolder): void
    {
        if (isset($this->beforeMove[$uid])) {
            ($this->beforeMove[$uid])($this);
        }
        if (!isset($this->messages[$uid])) {
            throw new ApiError(404, 'message_not_found', 'No such message in this folder.');
        }
        if ($this->search('DELETED') !== []) {
            throw new ApiError(409, 'folder_has_deleted_messages', 'The folder holds messages marked deleted.');
        }
        if (isset($this->moveErrors[$uid])) {
            throw $this->moveErrors[$uid];
        }
        $this->calls[] = "move $uid $toFolder";
        if ($this->removeOnMove && !in_array($uid, $this->stuck, true)) {
            unset($this->messages[$uid]);
        }
    }

    public function close(): void
    {
        $this->closed = true;
    }
}
