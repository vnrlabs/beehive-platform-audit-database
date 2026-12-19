<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditDatabaseServiceProvider;

require_once __DIR__.'/AuditHostTestCase.php';

final class AuditDatabaseInstallTest extends AuditHostTestCase
{
    public function test_clean_laravel_hosts_discover_the_provider_with_only_the_required_packages(): void
    {
        $platformPackages = array_filter(InstalledVersions::getInstalledPackages(), static fn (string $package): bool => str_starts_with($package, 'vnrlabs/'));
        sort($platformPackages);
        self::assertSame(['vnrlabs/platform-audit-database', 'vnrlabs/platform-contracts'], $platformPackages);

        for ($boot = 0; $boot < 2; $boot++) {
            $this->inHost(function (Application $app): void {
                self::assertCount(1, $app->getProviders(AuditDatabaseServiceProvider::class));
                self::assertTrue($app['config']->has('platform-audit-database.connection'));
                self::assertNull($app['config']->get('platform-audit-database.connection'));
                self::assertSame([], $app['db']->getConnections());
            });
        }
    }
}
