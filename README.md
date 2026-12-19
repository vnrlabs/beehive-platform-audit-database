# Beehive Platform Audit Database

Install `vnrlabs/platform-audit-database` in a Laravel 13 host on PHP 8.5. Composer discovers its provider. The package uses Platform Contracts and Laravel's database layer.

The `platform-audit-database.connection` setting defaults to null, which selects Laravel's default database connection. To select another connection, set the option to its name from `config/database.php`. An explicitly configured invalid or unavailable connection fails visibly. The selected connection is shared by audit migrations, writes and inspection. For atomic business and audit writes, use the same Laravel connection and transaction for both.

From the package directory, run `composer validate --strict --no-check-lock` and `composer --working-dir=tests/ci test`. The test command installs the package and Platform Contracts in an isolated Laravel host.

## Migrate storage

Run `php artisan migrate` through the host. Laravel discovers the package migration, which creates a single `platform_audit_entries` table on the configured audit connection. For dedicated storage, set the connection before migrating and leave it selected for subsequent writes and reads. Track dedicated migrations on the intended connection using Laravel's native deployment configuration.

Remove the package or recorder binding to stop audit writes. Keep the table to retain existing history. Rolling back the table-creation migration explicitly drops the table and its records.

## Select the recorder

Bind `AuditRecorder::class` to `DatabaseAuditRecorder::class` in the host service provider to opt in. Use the publisher's package-bound `AuditEntryFactory` with the host-selected recorder. Each call inserts one UUID-keyed row and propagates write failures to the caller. Multiple events may share an operation or correlation ID. A host can bind a different recorder using the same contract.

Only submit approved metadata and field values. Recording preserves the publisher, the actual actor and any explicitly supplied effective actor, and stores time in UTC. An entry without valid publisher attribution fails visibly.

### Required audit writes

Open the business transaction on the same Laravel connection selected for auditing. Record inside that transaction and let required write exceptions reach the caller. The recorder leaves commit and rollback to that caller. A separate audit connection has its own transaction boundary, even when it points to the same physical database. Its successful write can survive a business rollback, so use the shared connection for operations requiring atomic audit.

## Inspect history

Bind `AuditReadScope::class` to a trusted service that applies the current operator's tenant and resource restrictions to the supplied query builder. Add the restrictions as SQL WHERE predicates. The scope runs inside a nested group, with publisher restrictions and caller filters applied separately. Missing or empty scope denies access.

Grant `platform-audit-database.entry.read` through native Gate to enable inspection. An operator sees entries from publishers whose explicit audit-read permission they hold in the current validated catalogue. `platform-audit-database.entry.read-all` includes historical publishers within the same host scope. A caller's filters only narrow the authorized result.

Resolve `AuditQueryService` from Laravel's container. `find($id)` returns an `AuditRecord` or null. `paginate(new AuditFilters(correlationId: 'CORR-1'), perPage: 25, page: 1)` returns a native length-aware paginator with scoped totals and newest-first order. Use `count($filters)` for scoped counts. Results contain the stored entry ID and immutable snapshot, including actual and effective actors when present. The actor filter selects the actual actor.

### Discover filter choices

Use `authorizedPublishers()` for a sorted list of permitted publisher names, including declared publishers with empty histories. With `entry.read-all`, the list also includes historical publisher names found within the current host scope.

Use `filterOptions(AuditFilterField $field, AuditFilters $filters = new AuditFilters, ?string $search = null, int $limit = 50)` for sorted distinct values of `Action`, `SubjectType`, or `ActorType`. The query keeps other filters and omits the selected field's filter. For actor type, it omits both actor type and actor ID. Search treats characters such as `%` and `_` literally and accepts up to 255 UTF-8 characters. The limit ranges from 1 to 100.

Use `canReadPublisher($publisher)` when deciding whether to show an audit link. It checks publisher access without reading any audit rows. Pass null for a link with no publisher selected. All three methods require the base inspection grant, a valid permission catalogue, and a trusted host scope. Follow links through the usual scoped history query.

### Example operator lookup

A host with the scope and Gate policies above can look up a request by correlation ID:

```php
$page = app(AuditQueryService::class)->paginate(
    new AuditFilters(correlationId: 'CORR-1'),
    perPage: 25,
);
```

A matching task entry can show actor `user:7`, subject `task:42`, request `REQ-1`, and the approved status change from `open` to `completed`. An unknown correlation returns an empty page. A denied lookup raises Laravel's authorization exception before querying audit storage.

The clean host suite runs on SQLite, MySQL 8.4 and PostgreSQL 17. For a dedicated test database with schema creation privileges, set `AUDIT_TEST_DRIVER` to `mysql` or `pgsql` and provide `AUDIT_TEST_HOST`, `AUDIT_TEST_DATABASE`, `AUDIT_TEST_USER` and `AUDIT_TEST_PASSWORD` before running `composer --working-dir=tests/ci test`.

## Standalone CI

Run `composer --working-dir=tests/ci test` with PHP 8.5, Git and Composer. The test fixture fetches the pinned standalone dependencies into a temporary directory. Development aliases exist only in the clean consumer fixture. See [migration provenance](MIGRATION_PROVENANCE.md) for the original source revision.
