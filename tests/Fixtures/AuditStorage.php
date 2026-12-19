<?php

declare(strict_types=1);

use Illuminate\Foundation\Application;
use Illuminate\Support\Str;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;

final class AuditStorage
{
    public static function withTable(Application $app, Closure $check, bool $explicit = false): void
    {
        $driver = getenv('AUDIT_TEST_DRIVER') ?: 'sqlite';
        $fixture = $driver === 'sqlite' ? ['driver' => 'sqlite', 'database' => ':memory:'] : [
            'driver' => $driver,
            'host' => getenv('AUDIT_TEST_HOST'),
            'database' => getenv('AUDIT_TEST_DATABASE') ?: 'audit_fixture',
            'username' => getenv('AUDIT_TEST_USER') ?: 'fixture',
            'password' => getenv('AUDIT_TEST_PASSWORD') ?: 'fixture-only',
            'charset' => $driver === 'mysql' ? 'utf8mb4' : 'utf8',
        ];
        $app['config']->set([
            'database.default' => $explicit ? 'default_fixture' : 'audit_fixture',
            'database.connections.default_fixture' => ['driver' => 'sqlite', 'database' => ':memory:'],
            'database.connections.audit_fixture' => $fixture,
            'platform-audit-database.connection' => $explicit ? 'audit_fixture' : null,
        ]);
        $migration = require __DIR__.'/../../database/migrations/2026_12_11_000000_create_platform_audit_entries.php';
        $migration->up();

        try {
            $check($app->make(AuditConnection::class)->resolve(), $migration);
        } finally {
            $migration->down();
        }
    }

    public static function row(array $overrides = []): array
    {
        return $overrides + [
            'id' => (string) Str::uuid(),
            'package_name' => 'example/audit-test',
            'action' => 'task.completed',
            'subject_type' => 'task',
            'subject_id' => '42',
            'occurred_at' => '2026-12-11 18:00:00.123456',
            'metadata' => '{}',
        ];
    }
}
