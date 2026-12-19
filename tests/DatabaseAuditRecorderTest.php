<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\ChangeSnapshots;
use VnrLabs\Beehive\PlatformAuditDatabase\DatabaseAuditRecorder;
use VnrLabs\Beehive\PlatformContracts\ActorReference;
use VnrLabs\Beehive\PlatformContracts\AuditContext;
use VnrLabs\Beehive\PlatformContracts\AuditEntry;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\AuditRecorder;
use VnrLabs\Beehive\PlatformContracts\CorrelationId;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;
use VnrLabs\Beehive\PlatformContracts\RequestId;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class DatabaseAuditRecorderTest extends AuditHostTestCase
{
    public function test_records_complete_snapshots_and_two_publishers_can_share_event_and_operation_ids(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                self::assertFalse($app->bound(AuditRecorder::class));
                $app->bind(AuditRecorder::class, DatabaseAuditRecorder::class);
                $changes = new FieldChangeCollection([
                    new FieldChange('status', FieldValue::present('open'), FieldValue::present('completed')),
                    new FieldChange('owner', FieldValue::absent(), FieldValue::present(null)),
                ]);
                $context = new AuditContext(
                    occurredAt: new DateTimeImmutable('2026-12-11T13:00:00.123456-05:00'),
                    actor: new ActorReference('user', '7'),
                    requestId: new RequestId('REQ-1'), correlationId: new CorrelationId('CORR-1'),
                    operationId: 'OP-1', tenantId: 'org-1',
                );
                foreach (['first/tasks', 'second/tasks'] as $publisher) {
                    $factory = new AuditEntryFactory($publisher, recorder: static fn () => $app->make(AuditRecorder::class));
                    $factory->create('task.completed', 'task', '42', $context)->withChanges($changes)
                        ->withMetadata(['channel' => 'operator'])->record();
                }
                $rows = $db->table(AuditConnection::TABLE)->orderBy('package_name')->get();
                self::assertSame(['first/tasks', 'second/tasks'], $rows->pluck('package_name')->all());
                self::assertCount(2, $rows->pluck('id')->unique());
                foreach ($rows as $row) {
                    self::assertTrue(Str::isUuid($row->id));
                    self::assertSame(['task.completed', 'task', '42', 'user', '7'], [$row->action, $row->subject_type, $row->subject_id, $row->actor_type, $row->actor_id]);
                    self::assertSame(['REQ-1', 'CORR-1', 'OP-1', 'org-1'], [$row->request_id, $row->correlation_id, $row->operation_id, $row->tenant_id]);
                    self::assertSame('2026-12-11 18:00:00.123456', $row->occurred_at);
                    self::assertSame(['channel' => 'operator'], json_decode($row->metadata, true, flags: JSON_THROW_ON_ERROR));
                    self::assertEquals($changes, ChangeSnapshots::decode($row->changes));
                }

                $alternate = new class implements AuditRecorder
                {
                    public ?AuditEntry $entry = null;

                    public function record(AuditEntry $entry): void
                    {
                        $this->entry = $entry;
                    }
                };
                $app->instance(AuditRecorder::class, $alternate);
                $factory->create('task.completed', 'task', '42')->record();
                self::assertSame('second/tasks', $alternate->entry?->packageName);
                self::assertSame(2, $db->table(AuditConnection::TABLE)->count());
            });
        });
    }

    public function test_explicit_connection_preserves_actual_and_effective_actor_pairs_and_rejects_invalid_attribution(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $recorder = $app->make(DatabaseAuditRecorder::class);
                $publisher = new AuditEntryFactory('example/tasks', recorder: static fn () => $recorder);
                $publisher->create('task.completed', 'task', '1')->withActor(new ActorReference('user', 'admin'))
                    ->withEffectiveActor(new ActorReference('user', 'owner'))->record();
                $publisher->create('task.completed', 'task', '2')->withActor(new ActorReference('user', 'admin'))->record();
                $publisher->create('task.completed', 'task', '3')->record();
                $rows = $db->table(AuditConnection::TABLE)->orderBy('subject_id')->get();
                self::assertSame(['admin', 'admin', null], $rows->pluck('actor_id')->all());
                self::assertSame(['owner', null, null], $rows->pluck('effective_actor_id')->all());
                self::assertSame(['user', null, null], $rows->pluck('effective_actor_type')->all());
                self::assertSame([null, null, null], $rows->pluck('changes')->all());
                self::assertFalse($app['db']->connection()->getSchemaBuilder()->hasTable(AuditConnection::TABLE));

                $this->rejected(fn () => $publisher->create('task.completed', 'task', '4')->withEffectiveActor(new ActorReference('user', 'owner'))->record());
                foreach ([null, 'incorrect'] as $identity) {
                    $this->rejected(fn () => $recorder->record(new AuditEntry('trusted.legacy.action', 'task', '5', new DateTimeImmutable, packageName: $identity)));
                }
                self::assertSame(3, $db->table(AuditConnection::TABLE)->count());
                $recorder->record(new AuditEntry('trusted.legacy.action', 'task', '6', new DateTimeImmutable, packageName: 'example/tasks'));
                self::assertSame('trusted.legacy.action', $db->table(AuditConnection::TABLE)->where('subject_id', '6')->value('action'));

                $app['config']->set('platform-audit-database.connection', 'unconfigured');
                try {
                    $this->rejected(fn () => $publisher->create('task.completed', 'task', '4')->record());
                } finally {
                    $app['config']->set('platform-audit-database.connection', 'audit_fixture');
                }
                self::assertSame(4, $db->table(AuditConnection::TABLE)->count());
            }, explicit: true);
        });
    }

    public function test_required_write_failure_reaches_the_caller(): void
    {
        $this->inHost(function (Application $app): void {
            $app['config']->set(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:']);
            $publisher = new AuditEntryFactory('example/tasks', recorder: static fn () => $app->make(DatabaseAuditRecorder::class));

            $this->expectException(QueryException::class);
            $publisher->create('task.completed', 'task', '42')->record();
        });
    }

    private function rejected(Closure $work): void
    {
        try {
            $work();
            self::fail('Expected audit recording to fail.');
        } catch (InvalidArgumentException $failure) {
            self::assertNotSame('', $failure->getMessage());
        }
    }
}
