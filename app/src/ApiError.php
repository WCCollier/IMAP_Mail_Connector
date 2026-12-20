<?php
declare(strict_types=1);

namespace MailApi;

/** An error that is safe to show to a client. Messages must never contain input values. */
final class ApiError extends \RuntimeException
{
    public function __construct(
        public readonly int $status,
        public readonly string $errorCode,
        string $message,
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    /** @return array<string,mixed> */
    public function toArray(): array
    {
        $e = ['code' => $this->errorCode, 'message' => $this->getMessage()];
        if ($this->retryAfter !== null) {
            $e['retry_after'] = $this->retryAfter;
        }
        return $e;
    }
}
