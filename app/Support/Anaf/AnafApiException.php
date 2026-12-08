<?php

namespace App\Support\Anaf;

use RuntimeException;

/**
 * An ANAF call failed. The message is written for the user (Romanian).
 */
class AnafApiException extends RuntimeException
{
    /** True when the user must connect again (token refused or expired). */
    public bool $needsReconnect = false;

    public static function reconnect(string $message): self
    {
        $exception = new self($message);
        $exception->needsReconnect = true;

        return $exception;
    }
}
