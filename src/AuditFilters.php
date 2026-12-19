<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use DateTimeImmutable;
use VnrLabs\Beehive\PlatformContracts\ActorReference;

final readonly class AuditFilters
{
    public function __construct(
        public ?string $packageName = null,
        public ?string $action = null,
        public ?string $subjectType = null,
        public ?string $subjectId = null,
        public ?ActorReference $actor = null,
        public ?string $requestId = null,
        public ?string $correlationId = null,
        public ?string $operationId = null,
        public ?string $tenantId = null,
        public ?DateTimeImmutable $occurredFrom = null,
        public ?DateTimeImmutable $occurredThrough = null,
    ) {}
}
