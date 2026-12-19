<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

/** @internal */
final readonly class AuditPermissionContributor implements PermissionContributor
{
    public function __construct(private PermissionDefinitionFactory $factory) {}

    public function permissions(): iterable
    {
        $group = 'platform-audit-database::permissions.group';
        yield $this->factory->fromAbilityKey(AuditPermissions::ENTRY_READ, 'platform-audit-database::permissions.entry_read', $group);
        yield $this->factory->fromAbilityKey(AuditPermissions::ENTRY_READ_ALL, 'platform-audit-database::permissions.entry_read_all', $group);
    }
}
