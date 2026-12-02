<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Audit;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class PdoAuditRepository implements AuditRepositoryInterface
{
    private const EQUALITY_FILTERS = ['actor_type', 'actor_id', 'action', 'target_type', 'target_id', 'outcome'];

    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function listEvents(array $filters, int $limit, int $offset): array
    {
        $where = ['created_at_utc >= :from_utc', 'created_at_utc < :to_utc'];
        $params = ['from_utc' => $filters['from_utc'], 'to_utc' => $filters['to_utc']];
        foreach (self::EQUALITY_FILTERS as $column) {
            if (($filters[$column] ?? null) !== null) {
                $where[] = $column . ' = :' . $column;
                $params[$column] = $filters[$column];
            }
        }
        $whereSql = implode(' AND ', $where);

        try {
            $pdo = ($this->connectionFactory)();
            if (!$pdo instanceof PDO) {
                throw new AuditPersistenceException('A conexão de auditoria está indisponível.');
            }

            $count = $pdo->prepare('SELECT COUNT(*) FROM security_audit_events WHERE ' . $whereSql);
            $count->execute($params);
            $total = (int) $count->fetchColumn();

            // request_id e remote_address ficam fora da consulta: não são necessários à revisão operacional.
            $statement = $pdo->prepare(
                'SELECT event_id, actor_type, actor_id, action, target_type, target_id,
                        outcome, metadata_json, created_at_utc
                 FROM security_audit_events
                 WHERE ' . $whereSql . '
                 ORDER BY created_at_utc DESC, event_id DESC
                 LIMIT :limit OFFSET :offset'
            );
            foreach ($params as $name => $value) {
                $statement->bindValue(':' . $name, $value);
            }
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->execute();

            $records = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $metadata = $row['metadata_json'] === null ? null : json_decode((string) $row['metadata_json'], true);
                $records[] = [
                    'event_id' => (string) $row['event_id'],
                    'actor_type' => (string) $row['actor_type'],
                    'actor_id' => $row['actor_id'] === null ? null : (string) $row['actor_id'],
                    'action' => (string) $row['action'],
                    'target_type' => (string) $row['target_type'],
                    'target_id' => $row['target_id'] === null ? null : (string) $row['target_id'],
                    'outcome' => (string) $row['outcome'],
                    'metadata' => is_array($metadata) ? $metadata : null,
                    'created_at' => (new DateTimeImmutable((string) $row['created_at_utc'], new DateTimeZone('UTC')))
                        ->format('Y-m-d\TH:i:s.u\Z'),
                ];
            }

            return ['records' => $records, 'total' => $total];
        } catch (AuditPersistenceException $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new AuditPersistenceException('Não foi possível consultar a trilha de auditoria.', $exception);
        }
    }
}
