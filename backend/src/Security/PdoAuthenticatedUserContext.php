<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

use PDO;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;

final class PdoAuthenticatedUserContext implements AlertAccessContextInterface, PatientAccessContextInterface, DeviceManagementAccessContextInterface, ReportingAccessContextInterface, AuditAccessContextInterface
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
               AND can_read = 1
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
                   AND can_read = 1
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
        // DEC-004 reserves minimal patient-registry administration to the
        // administrator role. Patient grants do not elevate a viewer or
        // professional into a write-capable role.
        return $this->principal !== null && $this->principal['role'] === 'administrator';
    }

    public function canReadDevicesForPatient(string $patientId): bool
    {
        if ($this->principal === null || $patientId === '') {
            return false;
        }

        // Administrators manage the registry; other roles see a device only
        // through an active, explicit can_read grant for its current patient.
        if ($this->principal['role'] === 'administrator') {
            return true;
        }

        return $this->canAccessPatient($patientId);
    }

    public function canManageDevices(): bool
    {
        return $this->principal !== null && $this->principal['role'] === 'administrator';
    }

    public function canReadAuditTrail(): bool
    {
        // Governança: a trilha de segurança não contém medições nem alertas,
        // e fica restrita ao papel que administra usuários e dispositivos.
        return $this->principal !== null && $this->principal['role'] === 'administrator';
    }

    /**
     * Reporting scope intentionally excludes the administrator's patient-registry
     * management capability. Clinical aggregates require explicit can_read grants.
     *
     * @return list<string>
     */
    public function readablePatientIds(): array
    {
        if ($this->principal === null) {
            return [];
        }

        $statement = $this->connection()->prepare(
            'SELECT patient_id
             FROM user_patient_access
             WHERE user_id = :user_id
               AND is_active = 1
               AND can_read = 1
             ORDER BY patient_id'
        );
        $statement->execute(['user_id' => $this->principal['user_id']]);

        return array_values(array_map(
            static fn (array $row): string => (string) $row['patient_id'],
            $statement->fetchAll(PDO::FETCH_ASSOC)
        ));
    }

    private function connection(): PDO
    {
        if ($this->connection === null) {
            $this->connection = PdoConnectionFactory::fromEnvironment();
        }

        return $this->connection;
    }
}
