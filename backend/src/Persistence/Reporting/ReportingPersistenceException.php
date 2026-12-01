<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Reporting;

use RuntimeException;
use Throwable;

final class ReportingPersistenceException extends RuntimeException
{
    public function __construct(string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
