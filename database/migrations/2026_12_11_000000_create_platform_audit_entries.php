<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use VnrLabs\Beehive\PlatformAuditDatabase\AuditConnection;

return new class extends Migration
{
    public function getConnection(): string
    {
        return app(AuditConnection::class)->resolve()->getName();
    }

    public function up(): void
    {
        $connection = app(AuditConnection::class)->resolve();
        $connection->getSchemaBuilder()->create(AuditConnection::TABLE, static function (Blueprint $table) use ($connection): void {
            if ($connection->getDriverName() === 'mysql') {
                $table->charset('utf8mb4');
                $table->collation('utf8mb4_0900_bin');
            }

            $table->uuid('id')->primary();
            $table->string('package_name');
            $table->string('action');
            $table->string('subject_type');
            $table->string('subject_id');
            $table->string('actor_type')->nullable();
            $table->string('actor_id')->nullable();
            $table->string('effective_actor_type')->nullable();
            $table->string('effective_actor_id')->nullable();
            $table->dateTime('occurred_at', 6);
            $table->string('request_id')->nullable()->index();
            $table->string('correlation_id')->nullable()->index();
            $table->string('operation_id')->nullable()->index();
            $table->string('tenant_id')->nullable()->index();
            $table->json('metadata');
            $table->json('changes')->nullable();

            $table->index(['subject_type', 'subject_id']);
            $table->index(['actor_type', 'actor_id']);
            $table->index(['package_name', 'action']);
            $table->index(['occurred_at', 'id']);
        });
    }

    public function down(): void
    {
        app(AuditConnection::class)->resolve()->getSchemaBuilder()->dropIfExists(AuditConnection::TABLE);
    }
};
