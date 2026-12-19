<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Foundation\Application;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;

require_once __DIR__.'/AuditHostTestCase.php';
require_once __DIR__.'/Fixtures/AuditStorage.php';

final class AuditSchemaTest extends AuditHostTestCase
{
    public function test_migration_uses_named_connection_and_preserves_identifiers_and_index_constraints(): void
    {
        $this->inHost(function (Application $app): void {
            AuditStorage::withTable($app, function (Connection $db, Migration $migration) use ($app): void {
                self::assertSame('audit_fixture', $migration->getConnection());
                self::assertFalse($app['db']->connection()->getSchemaBuilder()->hasTable(AuditConnection::TABLE));
                $schema = $db->getSchemaBuilder();
                $columns = array_column($schema->getColumns(AuditConnection::TABLE), null, 'name');
                foreach (['package_name', 'action', 'subject_type', 'subject_id', 'occurred_at', 'metadata'] as $column) {
                    self::assertFalse($columns[$column]['nullable']);
                }
                foreach (['actor_type', 'actor_id', 'effective_actor_type', 'effective_actor_id', 'request_id', 'correlation_id', 'operation_id', 'tenant_id', 'changes'] as $column) {
                    self::assertTrue($columns[$column]['nullable']);
                }

                $indexes = array_column($schema->getIndexes(AuditConnection::TABLE), null, 'name');
                self::assertContains(['id'], array_column(array_filter($indexes, static fn (array $index): bool => $index['primary']), 'columns'));
                $lookup = array_column(array_filter($indexes, static fn (array $index): bool => ! $index['unique']), 'columns');
                foreach ([['subject_type', 'subject_id'], ['actor_type', 'actor_id'], ['request_id'], ['correlation_id'], ['operation_id'], ['tenant_id'], ['package_name', 'action'], ['occurred_at', 'id']] as $index) {
                    self::assertContains($index, $lookup);
                }
                self::assertSame([], $schema->getForeignKeys(AuditConnection::TABLE));

                $populated = AuditStorage::row([
                    'actor_type' => 'user', 'actor_id' => '1', 'effective_actor_type' => 'user', 'effective_actor_id' => '2',
                    'request_id' => 'request', 'operation_id' => 'operation', 'correlation_id' => 'correlation', 'tenant_id' => 'tenant',
                ]);
                $ordinary = AuditStorage::row(['actor_type' => 'user', 'actor_id' => '3']);
                $db->table(AuditConnection::TABLE)->insert($populated);
                $db->table(AuditConnection::TABLE)->insert($ordinary);
                $stored = $db->table(AuditConnection::TABLE)->find($populated['id']);
                unset($populated['metadata']);
                foreach ($populated as $field => $value) {
                    self::assertSame($value, $stored->{$field});
                }
                $storedOrdinary = $db->table(AuditConnection::TABLE)->find($ordinary['id']);
                self::assertSame([null, null, null, null], [$storedOrdinary->effective_actor_type, $storedOrdinary->effective_actor_id, $storedOrdinary->request_id, $storedOrdinary->correlation_id]);
            }, explicit: true);
            self::assertFalse($app['db']->connection('audit_fixture')->getSchemaBuilder()->hasTable(AuditConnection::TABLE));
        });
    }
}
