<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditFilterField;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditFilters;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditPermissions;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditQueryService;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditReadScope;
use VnrLabs\Beehive\PlatformAuditDatabase\ChangeSnapshots;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PermissionCatalog;
use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinition;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class AuditQueryServiceTest extends AuditHostTestCase
{
    public function test_all_reads_apply_host_and_publisher_scope_before_counting_or_looking_up_records(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db, Migration $migration) use ($app): void {
                $grants = [AuditPermissions::ENTRY_READ, 'tasks.audit.read', 'reports.audit.read'];
                $this->registerAuthorization($app, $grants);
                $app['config']->set('platform-audit-database.connection', null);
                $migration->up();
                $app['db']->connection()->table(AuditConnection::TABLE)->insert($this->row(30));
                $app['config']->set('platform-audit-database.connection', 'audit_fixture');

                $changes = new FieldChangeCollection([
                    new FieldChange('owner', FieldValue::absent(), FieldValue::present(null)),
                ]);
                $rows = [
                    $this->row(1, ['actor_type' => 'user', 'actor_id' => '7', 'effective_actor_type' => 'user', 'effective_actor_id' => '42', 'changes' => ChangeSnapshots::encode($changes)]),
                    $this->row(2, ['package_name' => 'partner/reports', 'actor_type' => 'user', 'actor_id' => '7']),
                    $this->row(3, ['package_name' => 'third/other']),
                    $this->row(4, ['tenant_id' => 'tenant-b']),
                    $this->row(5, ['subject_id' => '9']),
                    $this->row(6, ['tenant_id' => 'TENANT-A']),
                    $this->row(7, ['package_name' => 'former/archive']),
                ];
                $db->table(AuditConnection::TABLE)->insert(array_map(static fn (array $row): array => $row + [
                    'actor_type' => null, 'actor_id' => null, 'effective_actor_type' => null, 'effective_actor_id' => null, 'changes' => null,
                ], $rows));
                $service = $app->make(AuditQueryService::class);
                $db->enableQueryLog();
                $db->flushQueryLog();
                $page = $service->paginate(new AuditFilters(correlationId: 'CORR-1'), perPage: 1);
                self::assertSame(2, $page->total());
                self::assertSame($rows[1]['id'], $page->items()[0]->id);
                $log = $db->getQueryLog();
                self::assertCount(2, $log);
                foreach ($log as $query) {
                    self::assertSame(1, substr_count($query['query'], ' in ('));
                    self::assertEqualsCanonicalizing(['tenant-a', '42', 'partner/reports', 'example/tasks', 'CORR-1'], $query['bindings']);
                }
                self::assertSame($rows[0]['id'], $service->paginate(perPage: 1, page: 2)->items()[0]->id);
                self::assertSame(1, $service->count(new AuditFilters(packageName: 'example/tasks', action: 'task.completed')));
                self::assertSame(0, $service->count(new AuditFilters(packageName: 'third/other')));
                self::assertSame(0, $service->count(new AuditFilters(tenantId: 'tenant-b')));
                self::assertSame(0, $service->paginate(new AuditFilters(correlationId: 'unknown'))->total());
                self::assertNull($service->find('non-uuid'));
                self::assertNull($service->find($this->id(30)));
                foreach (array_slice($rows, 2) as $hidden) {
                    self::assertNull($service->find($hidden['id']));
                }

                $record = $service->find($rows[0]['id']);
                self::assertSame('example/tasks', $record->entry->packageName);
                self::assertSame('task.completed', $record->entry->action);
                self::assertEquals($changes, $record->entry->changes);
                self::assertEquals(new ActorReference('user', '7'), $record->entry->actor);
                self::assertEquals(new ActorReference('user', '42'), $record->entry->effectiveActor);
                self::assertNull($service->find($rows[1]['id'])->entry->effectiveActor);
                self::assertSame(2, $service->count(new AuditFilters(actor: new ActorReference('user', '7'))));
                self::assertSame(0, $service->count(new AuditFilters(actor: new ActorReference('user', '42'))));

                $grants = [AuditPermissions::ENTRY_READ, AuditPermissions::ENTRY_READ_ALL];
                self::assertSame(4, $service->count());
                self::assertNotNull($service->find($rows[6]['id']));
                self::assertNull($service->find($rows[3]['id']));
                $app->instance(PermissionCatalog::class, new PermissionCatalog([new stdClass]));
                $db->flushQueryLog();
                try {
                    $service->count();
                    self::fail('Expected invalid catalogue to fail before a query.');
                } catch (InvalidArgumentException) {
                    self::assertSame([], $db->getQueryLog());
                }

                $grants = [AuditPermissions::ENTRY_READ_ALL];
                $this->denied(fn () => $service->find($rows[0]['id']));
                $this->denied(fn () => $service->paginate());
                $this->denied(fn () => $service->count());
                self::assertSame([], $db->getQueryLog());
            }, explicit: true);
        });
    }

    public function test_missing_or_empty_host_scope_denies_and_an_invalid_explicit_connection_fails(): void
    {
        $this->inHost(function (Application $app): void {
            $grants = [AuditPermissions::ENTRY_READ, AuditPermissions::ENTRY_READ_ALL];
            $this->registerAuthorization($app, $grants);
            $service = $app->make(AuditQueryService::class);
            unset($app[AuditReadScope::class]);
            $this->denied(fn () => $service->count());
            $app['config']->set(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            $app->instance(AuditReadScope::class, new class implements AuditReadScope
            {
                public function constrain(Builder $query): void {}
            });
            $this->denied(fn () => $service->count());
            $this->registerAuthorization($app, $grants);
            $app['config']->set('platform-audit-database.connection', 'wrong-connection');

            $this->expectException(InvalidArgumentException::class);
            $service->count();
        });
    }

    public function test_publisher_choices_and_links_do_not_require_record_existence(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $grants = [AuditPermissions::ENTRY_READ, 'tasks.audit.read', 'reports.audit.read'];
                $this->registerAuthorization($app, $grants);
                // Simulate imported historical records with missing publisher attribution.
                $db->getSchemaBuilder()->table(AuditConnection::TABLE, function (Blueprint $table): void {
                    $table->string('package_name')->nullable()->change();
                });
                foreach ([
                    $this->row(1),
                    $this->row(2, ['package_name' => 'former/archive']),
                    $this->row(3, ['package_name' => 'former/archive']),
                    $this->row(4, ['package_name' => 'former/private', 'tenant_id' => 'tenant-b']),
                    $this->row(5, ['package_name' => null]),
                    $this->row(6, ['package_name' => 'third/other', 'subject_id' => '99']),
                ] as $row) {
                    $db->table(AuditConnection::TABLE)->insert($row);
                }

                $service = $app->make(AuditQueryService::class);
                $db->enableQueryLog();
                self::assertSame(['example/tasks', 'partner/reports'], $service->authorizedPublishers());
                self::assertTrue($service->canReadPublisher('partner/reports'));
                self::assertTrue($service->canReadPublisher(null));
                self::assertFalse($service->canReadPublisher('third/other'));
                self::assertFalse($service->canReadPublisher('former/archive'));
                self::assertSame([], $db->getQueryLog());

                $grants = [AuditPermissions::ENTRY_READ, 'reports.audit.read'];
                self::assertSame(['partner/reports'], $service->authorizedPublishers());
                self::assertSame([], $service->filterOptions(AuditFilterField::Action, new AuditFilters(packageName: 'former/archive')));
                self::assertSame(0, $service->count(new AuditFilters(packageName: 'example/tasks')));

                $grants[] = AuditPermissions::ENTRY_READ_ALL;
                $db->flushQueryLog();
                self::assertTrue($service->canReadPublisher('former/archive'));
                self::assertSame([], $db->getQueryLog());
                self::assertSame(['example/tasks', 'former/archive', 'partner/reports'], $service->authorizedPublishers());
                self::assertCount(1, $db->getQueryLog());
            }, explicit: true);
        });
    }

    public function test_options_are_distinct_scoped_bounded_and_search_uses_literal_text(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $grants = [AuditPermissions::ENTRY_READ, 'tasks.audit.read', 'reports.audit.read'];
                $this->registerAuthorization($app, $grants);
                foreach ([
                    $this->row(1, ['action' => 'task.%_!', 'actor_type' => 'system', 'actor_id' => '1']),
                    $this->row(2, ['action' => 'task.%_!', 'actor_type' => 'system', 'actor_id' => '2']),
                    $this->row(3, ['action' => 'task.abc!', 'actor_type' => 'user', 'actor_id' => '7']),
                    $this->row(4, ['action' => 'task.hidden', 'tenant_id' => 'tenant-b', 'actor_type' => 'hidden', 'actor_id' => '7']),
                    $this->row(5, ['action' => 'task.hidden', 'package_name' => 'third/other']),
                    $this->row(6, ['action' => 'task.hidden', 'package_name' => 'partner/reports']),
                    $this->row(7, ['action' => 'task.hidden', 'correlation_id' => 'different']),
                    $this->row(8, ['action' => 'task.abc!', 'subject_type' => 'report']),
                ] as $row) {
                    $db->table(AuditConnection::TABLE)->insert($row);
                }

                $service = $app->make(AuditQueryService::class);
                $filters = new AuditFilters(packageName: 'example/tasks', action: 'ignored', correlationId: 'CORR-1');
                self::assertSame(['task.%_!', 'task.abc!'], $service->filterOptions(AuditFilterField::Action, $filters));
                self::assertSame(['task.%_!'], $service->filterOptions(AuditFilterField::Action, $filters, '%_!'));
                self::assertSame(['task.%_!'], $service->filterOptions(AuditFilterField::Action, $filters, limit: 1));
                self::assertSame([], $service->filterOptions(AuditFilterField::Action, $filters, "' OR 1=1"));
                self::assertSame(['report', 'task'], $service->filterOptions(AuditFilterField::SubjectType, new AuditFilters(
                    packageName: 'example/tasks', action: 'task.abc!', subjectType: 'ignored',
                )));
                self::assertSame(['system', 'user'], $service->filterOptions(AuditFilterField::ActorType, new AuditFilters(
                    packageName: 'example/tasks', actor: new ActorReference('user', '7'), correlationId: 'CORR-1',
                )));
                self::assertNull(AuditFilterField::tryFrom('action, tenant_id'));

                $db->enableQueryLog();
                foreach ([["bad\0", 50], ["\xff", 50], [str_repeat('é', 256), 50], [null, 0], [null, 101]] as [$search, $limit]) {
                    try {
                        $service->filterOptions(AuditFilterField::Action, $filters, $search, $limit);
                        self::fail('Expected filter option validation to fail.');
                    } catch (InvalidArgumentException $failure) {
                        self::assertSame($search === null
                            ? 'platform-audit-database::audit.invalid_option_limit'
                            : 'platform-audit-database::audit.invalid_option_search', $failure->getMessage());
                    }
                }
                self::assertSame([], $db->getQueryLog());
            }, explicit: true);
        });
    }

    public function test_all_discovery_operations_require_a_grant_catalogue_and_host_scope(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $grants = [AuditPermissions::ENTRY_READ];
                $this->registerAuthorization($app, $grants);
                $service = $app->make(AuditQueryService::class);
                $catalogue = $app->make(PermissionCatalog::class);
                $scope = $app->make(AuditReadScope::class);
                $db->enableQueryLog();

                foreach ([
                    $service->authorizedPublishers(...),
                    fn () => $service->canReadPublisher('example/tasks'),
                    fn () => $service->filterOptions(AuditFilterField::Action),
                ] as $lookup) {
                    $grants = [];
                    $this->denied($lookup);
                    $grants = [AuditPermissions::ENTRY_READ, AuditPermissions::ENTRY_READ_ALL];

                    unset($app[PermissionCatalog::class]);
                    $this->denied($lookup);
                    $app->instance(PermissionCatalog::class, new PermissionCatalog([new stdClass]));
                    try {
                        $lookup();
                        self::fail('Expected malformed catalogue to fail.');
                    } catch (InvalidArgumentException $failure) {
                        self::assertSame('platform-contracts::exceptions.invalid_permission_contributor', $failure->getMessage());
                    }
                    $app->instance(PermissionCatalog::class, $catalogue);

                    unset($app[AuditReadScope::class]);
                    $this->denied($lookup);
                    $app->instance(AuditReadScope::class, new class implements AuditReadScope
                    {
                        public function constrain(Builder $query): void {}
                    });
                    $this->denied($lookup);
                    $app->instance(AuditReadScope::class, $scope);
                }
                self::assertSame([], $db->getQueryLog());
            }, explicit: true);
        });
    }

    private function registerAuthorization(Application $app, array &$grants): void
    {
        $app->make(Gate::class)->before(static function (?object $user, string $ability) use (&$grants): bool {
            return in_array($ability, $grants, true);
        });
        $app->instance(AuditReadScope::class, new class implements AuditReadScope
        {
            public function constrain(Builder $query): void
            {
                $query->where('tenant_id', 'tenant-a')->where('subject_id', '42');
            }
        });
        $app->instance(PermissionCatalog::class, new PermissionCatalog([new class implements PermissionContributor
        {
            public function permissions(): iterable
            {
                yield new PermissionDefinitionFactory(new PackageIdentity('example/tasks'))->auditRead();
                yield new PermissionDefinitionFactory(new PackageIdentity('partner/reports'))->auditRead();
                yield new PermissionDefinition('other.audit.read', 'fixture.label');
            }
        }]));
    }

    private function row(int $number, array $overrides = []): array
    {
        return AuditStorage::row($overrides + [
            'id' => $this->id($number),
            'package_name' => 'example/tasks',
            'correlation_id' => 'CORR-1',
            'tenant_id' => 'tenant-a',
        ]);
    }

    private function id(int $number): string
    {
        return sprintf('00000000-0000-4000-8000-%012d', $number);
    }

    private function denied(Closure $lookup): void
    {
        try {
            $lookup();
            self::fail('Expected audit inspection to be denied.');
        } catch (AuthorizationException) {
            self::assertTrue(true);
        }
    }
}
