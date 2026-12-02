<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Audit;

interface AuditRepositoryInterface
{
    /**
     * Eventos de security_audit_events no intervalo [from_utc, to_utc), do mais recente ao mais antigo.
     *
     * @param array{
     *   from_utc:string,
     *   to_utc:string,
     *   actor_type:?string,
     *   actor_id:?string,
     *   action:?string,
     *   target_type:?string,
     *   target_id:?string,
     *   outcome:?string
     * } $filters
     * @return array{records:list<array<string,mixed>>,total:int}
     */
    public function listEvents(array $filters, int $limit, int $offset): array;
}
