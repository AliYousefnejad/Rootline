<?php

namespace App\Modules\Notify;

use RuntimeException;

/** The message never contains a token or webhook URL. */
final class NotifyException extends RuntimeException
{
    private function __construct(
        string $message,
        /** Whether trying again can help. */
        public readonly bool $temporary,
        /** Seconds to wait, if the service said so. */
        public readonly ?int $retryAfter = null,
    ) {
        parent::__construct($message);
    }

    public static function temporary(string $reason, ?int $retryAfter = null): self
    {
        return new self("temporary failure: {$reason}", true, $retryAfter);
    }

    public static function permanent(string $reason): self
    {
        return new self("permanent failure: {$reason}", false);
    }
}
