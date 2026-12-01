<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Patients;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

final class PdoPatientRepository implements PatientRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function listPatients(
        array $filters,
        array $accessiblePatientIds,
        int $limit,
        int $offset
    ): array {
        $scope = $this->normaliseScope($accessiblePatientIds);
        if ($scope === []) {
            return ['records' => [], 'total' => 0];
        }

        $pdo = $this->connection();
        try {
            $where = [];
            $parameters = [];
            $scopePlaceholders = [];
            foreach ($scope as $index => $patientId) {
                $name = ':scope_' . $index;
                $scopePlaceholders[] = $name;
                $parameters[$name] = $patientId;
            }
            $where[] = 'patient_id IN (' . implode(', ', $scopePlaceholders) . ')';

            $search = $filters['search'] ?? null;
            if (is_string($search) && $search !== '') {
                $where[] = '(LOCATE(:search_id, patient_id) > 0 OR LOCATE(:search_name, display_name) > 0)';
                $parameters[':search_id'] = $search;
                $parameters[':search_name'] = $search;
            }

            $status = $filters['status'] ?? null;
            if (is_string($status) && $status !== '') {
                $where[] = 'status = :status';
                $parameters[':status'] = $status;
            }

            $whereSql = ' WHERE ' . implode(' AND ', $where);
            $count = $pdo->prepare('SELECT COUNT(*) FROM patients' . $whereSql);
            $this->bindStrings($count, $parameters);
            $count->execute();
            $total = (int) $count->fetchColumn();

            $statement = $pdo->prepare(
                'SELECT patient_id, display_name, status, created_at, updated_at
                 FROM patients'
                . $whereSql .
                ' ORDER BY display_name ASC, patient_id ASC
                  LIMIT :limit OFFSET :offset'
            );
            $this->bindStrings($statement, $parameters);
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->execute();

            $records = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $records[] = $this->mapRow($row);
            }

            return ['records' => $records, 'total' => $total];
        } catch (Throwable $exception) {
            throw new PatientPersistenceException('Não foi possível consultar os pacientes.', $exception);
        }
    }

    public function findPatient(string $patientId): ?array
    {
        $pdo = $this->connection();
        try {
            return $this->findOnConnection($pdo, $patientId);
        } catch (Throwable $exception) {
            throw new PatientPersistenceException('Não foi possível consultar o perfil do paciente.', $exception);
        }
    }

    public function createPatient(string $patientId, string $displayName): array
    {
        $pdo = $this->connection();
        try {
            $statement = $pdo->prepare(
                'INSERT INTO patients (
                    patient_id, display_name, status, created_at, updated_at
                ) VALUES (
                    :patient_id, :display_name, :status, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
                )'
            );
            $statement->execute([
                'patient_id' => $patientId,
                'display_name' => $displayName,
                'status' => 'active',
            ]);

            $patient = $this->findOnConnection($pdo, $patientId);
            if ($patient === null) {
                throw new \RuntimeException('O perfil inserido não foi encontrado na leitura subsequente.');
            }

            return $patient;
        } catch (PDOException $exception) {
            if (($exception->errorInfo[0] ?? $exception->getCode()) === '23000'
                && (int) ($exception->errorInfo[1] ?? 0) === 1062) {
                throw new PatientAlreadyExistsException('Já existe um paciente com este identificador.', 0, $exception);
            }
            throw new PatientPersistenceException('Não foi possível cadastrar o paciente.', $exception);
        } catch (PatientAlreadyExistsException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new PatientPersistenceException('Não foi possível cadastrar o paciente.', $exception);
        }
    }

    public function updatePatient(
        string $patientId,
        string $displayName,
        string $status
    ): ?array {
        $pdo = $this->connection();
        try {
            if ($this->findOnConnection($pdo, $patientId) === null) {
                return null;
            }

            $statement = $pdo->prepare(
                'UPDATE patients
                 SET display_name = :display_name,
                     status = :status,
                     updated_at = UTC_TIMESTAMP(6)
                 WHERE patient_id = :patient_id'
            );
            $statement->execute([
                'display_name' => $displayName,
                'status' => $status,
                'patient_id' => $patientId,
            ]);

            return $this->findOnConnection($pdo, $patientId);
        } catch (Throwable $exception) {
            throw new PatientPersistenceException('Não foi possível atualizar o paciente.', $exception);
        }
    }

    /** @return list<string> */
    private function normaliseScope(array $patientIds): array
    {
        $scope = [];
        foreach ($patientIds as $patientId) {
            if (!is_string($patientId)
                || $patientId === ''
                || preg_match('//u', $patientId) !== 1
                || preg_match('/\A.{1,128}\z/us', $patientId) !== 1) {
                continue;
            }
            $scope[$patientId] = $patientId;
        }
        return array_values($scope);
    }

    /** @param array<string,string> $parameters */
    private function bindStrings(PDOStatement $statement, array $parameters): void
    {
        foreach ($parameters as $name => $value) {
            $statement->bindValue($name, $value, PDO::PARAM_STR);
        }
    }

    /** @return array<string,mixed>|null */
    private function findOnConnection(PDO $pdo, string $patientId): ?array
    {
        $statement = $pdo->prepare(
            'SELECT patient_id, display_name, status, created_at, updated_at
             FROM patients WHERE patient_id = :patient_id'
        );
        $statement->execute(['patient_id' => $patientId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);

        return is_array($row) ? $this->mapRow($row) : null;
    }

    /** @param array<string,mixed> $row
     *  @return array<string,mixed>
     */
    private function mapRow(array $row): array
    {
        return [
            'patient_id' => (string) $row['patient_id'],
            'display_name' => (string) $row['display_name'],
            'status' => (string) $row['status'],
            'created_at' => self::formatUtc((string) $row['created_at']),
            'updated_at' => self::formatUtc((string) $row['updated_at']),
        ];
    }

    private static function formatUtc(string $value): string
    {
        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, $utc);
        if ($date === false) {
            throw new \RuntimeException('O banco retornou timestamp de paciente em formato inesperado.');
        }
        return $date->format('Y-m-d\TH:i:s.u\Z');
    }

    private function connection(): PDO
    {
        try {
            $pdo = ($this->connectionFactory)();
            if (!$pdo instanceof PDO) {
                throw new \UnexpectedValueException('A fábrica de conexão não retornou PDO.');
            }
            return $pdo;
        } catch (Throwable $exception) {
            throw new PatientPersistenceUnavailableException(
                'Não foi possível estabelecer conexão com o banco de dados.',
                $exception
            );
        }
    }
}
