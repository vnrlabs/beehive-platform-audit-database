<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;

/** @internal */
final readonly class PublisherScope
{
    public function __construct(private Gate $gate, private Container $app) {}

    /** @return Closure(Builder): Builder */
    public function authorize(): Closure
    {
        return $this->resolve()->constrain(...);
    }

    public function resolve(): AuthorizedPublishers
    {
        $this->gate->authorize(AuditPermissions::ENTRY_READ);
        if (! $this->app->bound(PermissionCatalog::class)) {
            throw new AuthorizationException('platform-audit-database::audit.catalogue_required');
        }

        $definitions = $this->app->make(PermissionCatalog::class)->auditReadPermissions();
        $all = $this->gate->allows(AuditPermissions::ENTRY_READ_ALL);
        $publishers = [];
        foreach ($definitions as $ability => $definition) {
            if ($all || $this->gate->allows($ability)) {
                $publishers[$definition->packageName] = true;
            }
        }

        return new AuthorizedPublishers(array_keys($publishers), $all);
    }
}
