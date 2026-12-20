<?php
declare(strict_types=1);

use MailApi\ApiError;
use MailApi\Outbound;

/** Records what would be sent; never touches a network. */
final class FakeOutbound implements Outbound
{
    /** @var list<array{conn:array,username:string,password:string,from:string,recipients:string[],message:string}> */
    public array $sent = [];
    public ?ApiError $error = null;
    public int $calls = 0;

    public function send(array $conn, string $username, #[\SensitiveParameter] string $password, string $from, array $recipients, string $message, float $deadline): void
    {
        $this->calls++;
        if ($this->error !== null) {
            throw $this->error;
        }
        $this->sent[] = compact('conn', 'username', 'password', 'from', 'recipients', 'message');
    }
}
