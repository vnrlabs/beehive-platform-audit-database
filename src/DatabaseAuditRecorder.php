<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use DateTimeZone;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;

final readonly class DatabaseAuditRecorder implements AuditRecorder
{
    public function __construct(private AuditConnection $connection) {}

    public function record(AuditEntry $entry): void
    {
        if ($entry->packageName === null) {
            throw new InvalidArgumentException('platform-audit-database::audit.publisher_required');
        }
        $publisher = new PackageIdentity($entry->packageName);

        $fields = [
            'package_name' => $publisher->fullName,
            'action' => $entry->action,
            'subject_type' => $entry->subjectType,
            'subject_id' => $entry->subjectId,
            'actor_type' => $entry->actor?->type,
            'actor_id' => $entry->actor?->id,
            'effective_actor_type' => $entry->effectiveActor?->type,
            'effective_actor_id' => $entry->effectiveActor?->id,
            'request_id' => $entry->requestId?->value,
            'correlation_id' => $entry->correlationId?->value,
            'operation_id' => $entry->operationId,
            'tenant_id' => $entry->tenantId,
        ];
        foreach ($fields as $value) {
            if ($value !== null && (trim($value) === '' || str_contains($value, "\0") || ! mb_check_encoding($value, 'UTF-8') || mb_strlen($value, 'UTF-8') > 255)) {
                throw new InvalidArgumentException('platform-audit-database::audit.invalid_identifier');
            }
        }

        $written = $this->connection->resolve()->table(AuditConnection::TABLE)->insert($fields + [
            'id' => (string) Str::uuid(),
            'occurred_at' => $entry->occurredAt->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
            'metadata' => json_encode($entry->metadata, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
            'changes' => ChangeSnapshots::encode($entry->changes),
        ]);
        if (! $written) {
            throw new RuntimeException('platform-audit-database::audit.write_failed');
        }
    }
}
