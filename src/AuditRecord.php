<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use stdClass;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\RequestId;

final readonly class AuditRecord
{
    public function __construct(public string $id, public AuditEntry $entry) {}

    /** @internal Hydrate only after applying the authorized database scope. */
    public static function fromRow(stdClass $row): self
    {
        try {
            $metadata = json_decode($row->metadata, associative: true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $failure) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_metadata', previous: $failure);
        }
        if (! is_array($metadata)) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_metadata');
        }

        return new self($row->id, new AuditEntry(
            action: $row->action,
            subjectType: $row->subject_type,
            subjectId: $row->subject_id,
            occurredAt: new DateTimeImmutable($row->occurred_at, new DateTimeZone('UTC')),
            actor: self::actor($row->actor_type, $row->actor_id),
            requestId: $row->request_id === null ? null : new RequestId($row->request_id),
            correlationId: $row->correlation_id === null ? null : new CorrelationId($row->correlation_id),
            operationId: $row->operation_id,
            tenantId: $row->tenant_id,
            metadata: $metadata,
            changes: ChangeSnapshots::decode($row->changes),
            packageName: $row->package_name,
            effectiveActor: self::actor($row->effective_actor_type, $row->effective_actor_id),
        ));
    }

    private static function actor(?string $type, ?string $id): ?ActorReference
    {
        if (($type === null) !== ($id === null)) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_actor');
        }

        return $type === null ? null : new ActorReference($type, $id);
    }
}
