<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use Composer\InstalledVersions;
use Illuminate\Contracts\Container\Container;
use Illuminate\Support\ServiceProvider;
use VnrLabs\Beehive\PlatformContracts\PackageIdentityResolver;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

final class AuditDatabaseServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/platform-audit-database.php', 'platform-audit-database');

        $factory = new PermissionDefinitionFactory(PackageIdentityResolver::fromManifest(__DIR__.'/../composer.json'));
        $this->app->when(AuditPermissionContributor::class)->needs(PermissionDefinitionFactory::class)
            ->give(static fn (): PermissionDefinitionFactory => $factory);
        $this->app->tag(AuditPermissionContributor::class, 'beehive.permissions');
        $this->app->singletonIf(PermissionCatalog::class, static fn (Container $app): PermissionCatalog => new PermissionCatalog(
            static fn (): iterable => $app->tagged('beehive.permissions'),
        ));
    }

    public function boot(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../database/migrations');
        $this->loadTranslationsFrom(__DIR__.'/../resources/lang', 'platform-audit-database');
        $this->loadTranslationsFrom(InstalledVersions::getInstallPath('vnrlabs/platform-contracts').'/lang', 'platform-contracts');
    }
}
