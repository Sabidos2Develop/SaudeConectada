<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

use PDO;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;

final class PdoDeviceCredentialAuthenticator implements DeviceCredentialAuthenticatorInterface
{
    public function __construct(private ?PDO $connection = null)
    {
    }

    public function authorize(Request $request, string $deviceId, string $patientId): bool
    {
        $header = $request->header('Authorization');
        if (
            $header === null
            || preg_match('/\ABearer ([a-f0-9]{64})\z/D', $header, $matches) !== 1
        ) {
            return false;
        }

        $pdo = $this->connection ?? PdoConnectionFactory::fromEnvironment();
        $tokenHash = hash('sha256', $matches[1], true);
        $statement = $pdo->prepare(
            'SELECT dc.credential_id
             FROM device_credentials dc
             INNER JOIN devices d ON d.device_id = dc.device_id
             INNER JOIN device_patient_assignments a
                ON a.device_id = d.device_id
               AND a.ended_at_utc IS NULL
               AND a.patient_id = :patient_id
             WHERE dc.token_hash = :token_hash
               AND dc.device_id = :device_id
               AND dc.revoked_at_utc IS NULL
               AND (dc.expires_at_utc IS NULL OR dc.expires_at_utc > UTC_TIMESTAMP(6))
               AND d.status = \'active\'
             LIMIT 1'
        );
        $statement->bindValue(':patient_id', $patientId, PDO::PARAM_STR);
        $statement->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
        $statement->bindValue(':device_id', $deviceId, PDO::PARAM_STR);
        $statement->execute();
        $credentialId = $statement->fetchColumn();

        if ($credentialId === false) {
            return false;
        }

        $touch = $pdo->prepare(
            'UPDATE device_credentials
             SET last_used_at_utc = UTC_TIMESTAMP(6)
             WHERE credential_id = :credential_id
               AND revoked_at_utc IS NULL'
        );
        $touch->execute(['credential_id' => $credentialId]);

        $deviceTouch = $pdo->prepare(
            'UPDATE devices
             SET last_seen_at_utc = UTC_TIMESTAMP(6)
             WHERE device_id = :device_id AND status = \'active\''
        );
        $deviceTouch->execute(['device_id' => $deviceId]);

        $audit = $pdo->prepare(
            'INSERT INTO security_audit_events (
                actor_type, actor_id, action, target_type, target_id,
                outcome, metadata_json, created_at_utc
             ) VALUES (
                \'device\', :actor_id, \'device.telemetry_authentication\',
                \'patient\', :target_id, \'success\', :metadata_json, UTC_TIMESTAMP(6)
             )'
        );
        $audit->execute([
            'actor_id' => $deviceId,
            'target_id' => $patientId,
            'metadata_json' => json_encode(
                ['credential_id' => (string) $credentialId],
                JSON_THROW_ON_ERROR
            ),
        ]);

        return true;
    }
}
