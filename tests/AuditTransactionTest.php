<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\QueryException;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;
use VnrLabs\Beehive\PlatformAuditDatabase\ChangeSnapshots;
use VnrLabs\Beehive\PlatformAuditDatabase\DatabaseAuditRecorder;
use VnrLabs\Beehive\PlatformContracts\AuditEntryFactory;
use VnrLabs\Beehive\PlatformContracts\FieldChange;
use VnrLabs\Beehive\PlatformContracts\FieldChangeCollection;
use VnrLabs\Beehive\PlatformContracts\FieldValue;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class AuditTransactionTest extends AuditHostTestCase
{
    public function test_native_transaction_commits_both_writes_or_rolls_both_back(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db) use ($app): void {
                $this->createBusinessTable($db);
                $original = static fn (): Builder => $db->table('fixture_audit_tasks')->where('id', 42);
                $recorder = $app->make(DatabaseAuditRecorder::class);
                $publisher = new AuditEntryFactory('example/tasks', recorder: static fn () => $recorder);
                $changes = new FieldChangeCollection([new FieldChange('status', FieldValue::present('open'), FieldValue::present('completed'))]);
                $audit = $publisher->create('task.completed', 'task', '42')->withChanges($changes);
                try {
                    $db->transaction(static function () use ($original, $audit): void {
                        $original()->update(['status' => 'completed']);
                        $audit->record();
                    });
                    self::assertSame('completed', $original()->value('status'));
                    self::assertEquals($changes, ChangeSnapshots::decode($db->table(AuditConnection::TABLE)->value('changes')));

                    $fixedId = Str::uuid();
                    Str::createUuidsUsing(static fn () => $fixedId);
                    try {
                        $db->transaction(static function () use ($original, $audit): void {
                            $original()->update(['status' => 'reopened']);
                            $audit->record();
                            $audit->record();
                        });
                        self::fail('Expected the database to reject a duplicate entry ID.');
                    } catch (QueryException) {
                        self::assertSame('completed', $original()->value('status'));
                        self::assertSame(1, $db->table(AuditConnection::TABLE)->count());
                    } finally {
                        Str::createUuidsNormally();
                    }

                    $db->beginTransaction();
                    $original()->update(['status' => 'reopened']);
                    $audit->record();
                    self::assertSame(2, $db->table(AuditConnection::TABLE)->count());
                    $db->rollBack();
                    self::assertSame('completed', $original()->value('status'));
                    self::assertSame(1, $db->table(AuditConnection::TABLE)->count());
                } finally {
                    if ($db->transactionLevel() > 0) {
                        $db->rollBack(0);
                    }
                    $db->getSchemaBuilder()->drop('fixture_audit_tasks');
                }
            });
        });
    }

    public function test_separate_audit_connection_can_commit_even_when_business_rolls_back(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $auditConnection) use ($app): void {
                $business = $app['db']->connection();
                $this->createBusinessTable($business);
                $task = $business->table('fixture_audit_tasks')->where('id', 42);
                $recorder = $app->make(DatabaseAuditRecorder::class);
                $publisher = new AuditEntryFactory('example/tasks', recorder: static fn () => $recorder);

                $business->beginTransaction();
                try {
                    $task->update(['status' => 'completed']);
                    $publisher->create('task.completed', 'task', '42')->record();
                } finally {
                    $business->rollBack();
                }

                self::assertSame('open', $task->value('status'));
                self::assertSame('task.completed', $auditConnection->table(AuditConnection::TABLE)->value('action'));
            }, explicit: true);
        });
    }

    private function createBusinessTable(Connection $db): void
    {
        $db->getSchemaBuilder()->create('fixture_audit_tasks', static function (Blueprint $table): void {
            $table->id();
            $table->string('status');
        });
        $db->table('fixture_audit_tasks')->insert(['id' => 42, 'status' => 'open']);
    }
}
