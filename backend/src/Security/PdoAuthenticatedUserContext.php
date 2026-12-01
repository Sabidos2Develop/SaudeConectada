<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

use PDO;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;

final class PdoAuthenticatedUserContext implements AlertAccessContextInterface, PatientAccessContextInterface
{
    private ?array $principal = null;
    private ?PDO $connection = null;

    public function __construct(private UserSessionService $sessions)
    {
    }

    public function bindRequest(Request $request): void
    {
        $this->principal = $this->sessions->bindRequest($request);
        $this->connection = null;
    }

    public function authenticatedActorId(): ?string
    {
        return $this->principal === null ? null : $this->principal['user_id'];
    }

    public function canAccessPatient(string $patientId): bool
    {
        if ($this->principal === null) {
            return false;
        }

        $statement = $this->connection()->prepare(
            'SELECT 1
             FROM user_patient_access
             WHERE user_id = :user_id
               AND patient_id = :patient_id
               AND is_active = 1
               AND (can_read = 1 OR can_manage_patient = 1)
             LIMIT 1'
        );
        $statement->execute([
            'user_id' => $this->principal['user_id'],
            'patient_id' => $patientId,
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function canReviewAlerts(string $patientId): bool
    {
        if ($this->principal === null || $this->principal['role'] !== 'health_professional') {
            return false;
        }

        $statement = $this->connection()->prepare(
            'SELECT 1
             FROM user_patient_access
             WHERE user_id = :user_id
               AND patient_id = :patient_id
               AND is_active = 1
               AND can_read = 1
               AND can_review_alerts = 1
             LIMIT 1'
        );
        $statement->execute([
            'user_id' => $this->principal['user_id'],
            'patient_id' => $patientId,
        ]);

        return $statement->fetchColumn() !== false;
    }

    public function accessiblePatientIds(): array
    {
        if ($this->principal === null) {
            return [];
        }

        // Administrators may manage the minimal patient registry, but this
        // list is not reused by alert or telemetry authorization.
        if ($this->principal['role'] === 'administrator') {
            $statement = $this->connection()->query(
                'SELECT patient_id FROM patients ORDER BY patient_id'
            );
        } else {
            $statement = $this->connection()->prepare(
                'SELECT patient_id
                 FROM user_patient_access
                 WHERE user_id = :user_id
                   AND is_active = 1
                   AND (can_read = 1 OR can_manage_patient = 1)
                 ORDER BY patient_id'
            );
            $statement->execute(['user_id' => $this->principal['user_id']]);
        }

        return array_values(array_map(
            static fn (array $row): string => (string) $row['patient_id'],
            $statement->fetchAll()
        ));
    }

    public function canCreatePatients(): bool
    {
        return $this->principal !== null && $this->principal['role'] === 'administrator';
    }

    public function canUpdatePatient(string $patientId): bool
    {
        if ($this->principal === null) {
            return false;
        }

        if ($this->principal['role'] === 'administrator') {
            return true;
        }

        $statement = $this->connection()->prepare(
            'SELECT 1
             FROM user_patient_access
             WHERE user_id = :user_id
               AND patient_id = :patient_id
               AND is_active = 1
               AND can_manage_patient = 1
             LIMIT 1'
        );
        $statement->execute([
            'user_id' => $this->principal['user_id'],
            'patient_id' => $patientId,
        ]);

        return $statement->fetchColumn() !== false;
    }

    private function connection(): PDO
    {
        if ($this->connection === null) {
            $this->connection = PdoConnectionFactory::fromEnvironment();
        }

        return $this->connection;
    }
}
