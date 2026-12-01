<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Patients;

use RuntimeException;
use Throwable;

final class PatientPersistenceUnavailableException extends RuntimeException
{
    public function __construct(string $message = 'Persistência indisponível.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
