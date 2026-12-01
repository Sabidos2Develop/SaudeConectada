<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Patients;

use RuntimeException;
use Throwable;

final class PatientPersistenceException extends RuntimeException
{
    public function __construct(string $message = 'Falha de persistência de pacientes.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
