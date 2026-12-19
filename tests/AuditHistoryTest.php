<?php

declare(strict_types=1);

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditFilters;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditPermissions;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditQueryService;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditReadScope;
use VnrLabs\Beehive\PlatformAuditDatabase\DatabaseAuditRecorder;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;
use VnrLabs\Beehive\PlatformContracts\PackageIdentity;
use VnrLabs\Beehive\PlatformContracts\PermissionContributor;
use VnrLabs\Beehive\PlatformContracts\PermissionDefinitionFactory;
use VnrLabs\Beehive\PlatformContracts\RequestId;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class AuditHistoryTest extends AuditHostTestCase
{
    public function test_operator_can_trace_a_task_change_through_the_host_selected_recorder_and_query_service(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $app->bind(AuditRecorder::class, DatabaseAuditRecorder::class);
                $identity = new PackageIdentity('example/tasks');
                $app->instance('fixture.tasks.permissions', new class(new PermissionDefinitionFactory($identity)) implements PermissionContributor
                {
                    public function __construct(private readonly PermissionDefinitionFactory $factory) {}

                    public function permissions(): iterable
                    {
                        yield $this->factory->auditRead();
                    }
                });
                $app->tag('fixture.tasks.permissions', 'beehive.permissions');
                $app->instance(AuditReadScope::class, new class implements AuditReadScope
                {
                    public function constrain(Builder $query): void
                    {
                        $query->where('tenant_id', 'tenant-a')->where('subject_type', 'task')->where('subject_id', '42');
                    }
                });
                $publisher = new AuditEntryFactory($identity, recorder: static fn () => $app->make(AuditRecorder::class));
                $changes = new FieldChangeCollection([
                    new FieldChange('status', FieldValue::present('open'), FieldValue::present('completed')),
                    new FieldChange('contact', FieldValue::present('[masked]'), FieldValue::present('[masked]'), masked: true),
                ]);
                foreach (['tenant-a', 'tenant-b'] as $tenant) {
                    $context = new AuditContext(
                        actor: new ActorReference('user', '7'),
                        requestId: new RequestId('REQ-1'),
                        correlationId: new CorrelationId('CORR-1'),
                        tenantId: $tenant,
                    );
                    $publisher->create('task.completed', 'task', '42', $context)->withChanges($changes)->record();
                }
                $publisher->create('task.completed', 'task', '99', $context)->withChanges($changes)->record();

                $gate = $app->make(Gate::class);
                $allowed = static fn (GenericUser $operator): bool => $operator->getAuthIdentifier() === 1;
                $gate->define(AuditPermissions::ENTRY_READ, $allowed);
                $gate->define('tasks.audit.read', $allowed);
                $app->instance(Gate::class, $gate->forUser(new GenericUser(['id' => 1])));
                $inspection = $app->make(AuditQueryService::class);
                $filters = new AuditFilters(correlationId: 'CORR-1');
                $page = $inspection->paginate($filters, perPage: 1);
                self::assertSame(1, $page->total());
                self::assertCount(1, $page->items());
                $record = $page->items()[0];
                self::assertEquals($record, $inspection->find($record->id));
                $entry = $record->entry;
                self::assertSame('tenant-a', $entry->tenantId);
                self::assertSame('task.completed', $entry->action);
                self::assertSame('42', $entry->subjectId);
                self::assertSame('7', $entry->actor?->id);
                self::assertSame('REQ-1', $entry->requestId?->value);
                self::assertSame('CORR-1', $entry->correlationId?->value);
                self::assertNull($entry->effectiveActor);
                self::assertEquals($changes, $entry->changes);
                self::assertSame([], $inspection->paginate(new AuditFilters(correlationId: 'unknown'))->items());
                self::assertSame(3, $db->table(AuditConnection::TABLE)->count());

                $app->instance(Gate::class, $gate->forUser(new GenericUser(['id' => 2])));
                $unauthorized = $app->make(AuditQueryService::class);
                $db->enableQueryLog();
                $db->flushQueryLog();
                $this->expectException(AuthorizationException::class);
                try {
                    $unauthorized->paginate($filters, perPage: 1);
                } finally {
                    self::assertSame([], $db->getQueryLog());
                }
            });
        });
    }

    public function test_artisan_discovers_and_rolls_back_the_package_migration(): void
    {
        $this->inHost(function (Application $app): void {
            $app['config']->set(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            $schema = $app['db']->connection()->getSchemaBuilder();
            $kernel = $app->make(Kernel::class);

            self::assertSame(0, $kernel->call('migrate', ['--force' => true]));
            self::assertTrue($schema->hasTable(AuditConnection::TABLE));
            self::assertSame(0, $kernel->call('migrate:rollback', ['--force' => true]));
            self::assertFalse($schema->hasTable(AuditConnection::TABLE));
        });
    }
}
