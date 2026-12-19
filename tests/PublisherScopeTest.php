<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditPermissions;
use VnrLabs\Beehive\PlatformAuditDatabase\DatabaseAuditRecorder;
use VnrLabs\Beehive\PlatformAuditDatabase\PublisherScope;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinition;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class PublisherScopeTest extends AuditHostTestCase
{
    public function test_native_contributor_owns_localized_inspection_operations_without_an_audit_opt_in(): void
    {
        $this->inHost(function (Application $app): void {
            $catalogue = $app->make(PermissionCatalog::class);
            $map = $catalogue->discover();
            self::assertSame([AuditPermissions::ENTRY_READ, AuditPermissions::ENTRY_READ_ALL], array_keys($map));
            self::assertSame([], $catalogue->auditReadPermissions());
            foreach ($map as $definition) {
                self::assertSame('vnrlabs/platform-audit-database', $definition->packageName);
                self::assertFalse($definition->isAuditRead);
                self::assertNotSame($definition->translationKey, __($definition->translationKey));
                self::assertSame('Audit inspection', __($definition->groupKey));
            }

            $this->expectException(AuthorizationException::class);
            $app->make(PublisherScope::class)->authorize();
        });
    }

    public function test_scope_uses_current_explicit_grants_in_one_bound_predicate_and_verifies_read_all(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $definitions = [
                    new PermissionDefinitionFactory(new PackageIdentity('example/tasks'))->auditRead(),
                    new PermissionDefinitionFactory(new PackageIdentity('partner/reports'))->auditRead(),
                    new PermissionDefinitionFactory(new PackageIdentity('example/third'))->auditRead(),
                    new PermissionDefinitionFactory(new PackageIdentity('example/ordinary'))->create('audit', 'read', 'fixture.label'),
                    new PermissionDefinition('legacy.audit.read', 'fixture.label'),
                ];
                $app->tag('fixture.publishers', 'beehive.permissions');
                $app->instance('fixture.publishers', $this->contributor($definitions));
                $grants = [AuditPermissions::ENTRY_READ, 'tasks.audit.read', 'reports.audit.read', 'ordinary.audit.read', 'legacy.audit.read'];
                $app->make(Gate::class)->before(static function (?object $user, string $ability) use (&$grants): bool {
                    return in_array($ability, $grants, true);
                });
                foreach (['example/tasks', 'partner/reports', 'example/third', 'example/ordinary', 'example/legacy', 'former/history'] as $publisher) {
                    $db->table(AuditConnection::TABLE)->insert(AuditStorage::row(['package_name' => $publisher]));
                }

                $scope = $app->make(PublisherScope::class);
                $query = fn () => $db->table(AuditConnection::TABLE)->orderBy('package_name');
                $selected = ($scope->authorize())($query());
                self::assertSame(['partner/reports', 'example/tasks'], $selected->getBindings());
                self::assertSame(1, substr_count($selected->toSql(), ' in ('));
                self::assertSame(['example/tasks', 'partner/reports'], $selected->pluck('package_name')->all());

                $app->instance('fixture.publishers', $this->contributor(array_slice($definitions, 1)));
                self::assertSame(['partner/reports'], ($scope->authorize())($query())->pluck('package_name')->all());
                $grants = [AuditPermissions::ENTRY_READ];
                self::assertSame(0, ($scope->authorize())($query())->count());
                $grants[] = AuditPermissions::ENTRY_READ_ALL;
                self::assertSame(6, ($scope->authorize())($query())->count());

                $app->instance('fixture.publishers', $this->contributor([new PermissionDefinition('malformed', 'label')]));
                try {
                    $scope->authorize();
                    self::fail('A read-all grant still requires complete catalogue validation.');
                } catch (InvalidArgumentException $failure) {
                    self::assertSame('platform-contracts::exceptions.invalid_permission_definition', $failure->getMessage());
                }

                unset($app[PermissionCatalog::class]);
                $recorder = $app->make(DatabaseAuditRecorder::class);
                new AuditEntryFactory('example/tasks', recorder: static fn () => $recorder)->create('task.completed', 'task', '42')->record();
                self::assertSame(7, $query()->count());
                $this->expectException(AuthorizationException::class);
                $this->expectExceptionMessage('platform-audit-database::audit.catalogue_required');
                $scope->authorize();
            });
        });
    }

    private function contributor(array $definitions): PermissionContributor
    {
        return new class($definitions) implements PermissionContributor
        {
            public function __construct(private readonly array $definitions) {}

            public function permissions(): iterable
            {
                yield from $this->definitions;
            }
        };
    }
}
