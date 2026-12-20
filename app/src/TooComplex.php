<?php
declare(strict_types=1);

namespace MailApi;

/** HTML that is too large or too slow to convert. Caught by MessageReader, reported per message. */
final class TooComplex extends \RuntimeException
{
}
