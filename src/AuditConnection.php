<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Connection;
use Illuminate\Database\DatabaseManager;
use InvalidArgumentException;

/** @internal */
final readonly class AuditConnection
{
    public const string TABLE = 'platform_audit_entries';

    public function __construct(private DatabaseManager $database, private Repository $config) {}

    public function resolve(): Connection
    {
        $name = $this->config->get('platform-audit-database.connection');
        if ($name !== null && (! is_string($name) || trim($name) === '')) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_connection');
        }

        return $this->database->connection($name);
    }
}
