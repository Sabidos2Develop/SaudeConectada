<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Devices;

use RuntimeException;
use Throwable;

class DevicePersistenceException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
