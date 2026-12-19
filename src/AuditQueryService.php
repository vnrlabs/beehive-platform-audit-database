<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use DateTimeZone;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\Query\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Str;
use InvalidArgumentException;

final readonly class AuditQueryService
{
    public function __construct(
        private PublisherScope $publishers,
        private AuditConnection $connection,
        private Container $app,
    ) {}

    public function find(string $id): ?AuditRecord
    {
        $query = $this->scopedQuery(new AuditFilters);
        if (! Str::isUuid($id)) {
            return null;
        }

        $record = $query->find($id);

        return $record === null ? null : AuditRecord::fromRow($record);
    }

    /** @return LengthAwarePaginator<int, AuditRecord> */
    public function paginate(AuditFilters $filters = new AuditFilters, int $perPage = 25, int $page = 1): LengthAwarePaginator
    {
        $query = $this->scopedQuery($filters);
        if ($perPage < 1 || $perPage > 100 || $page < 1 || $page > intdiv(PHP_INT_MAX, $perPage)) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_page');
        }

        return $query->orderByDesc('occurred_at')->orderByDesc('id')
            ->paginate($perPage, page: $page)->through(AuditRecord::fromRow(...));
    }

    public function count(AuditFilters $filters = new AuditFilters): int
    {
        return $this->scopedQuery($filters)->count();
    }

    /** @return list<string> */
    public function authorizedPublishers(): array
    {
        $publishers = $this->publishers->resolve();
        $query = $this->resourceScopedQuery();
        $names = $publishers->names;

        if ($publishers->all) {
            $historical = $query->whereNotNull('package_name')->distinct()->pluck('package_name')->all();
            $names = array_values(array_unique([...$names, ...$historical]));
        }

        sort($names, SORT_STRING);

        return $names;
    }

    public function canReadPublisher(?string $publisher): bool
    {
        $publishers = $this->publishers->resolve();
        $this->resourceScopedQuery();

        return $publisher === null || ($publisher !== '' && ($publishers->all || in_array($publisher, $publishers->names, true)));
    }

    /** @return list<string> */
    public function filterOptions(
        AuditFilterField $field,
        AuditFilters $filters = new AuditFilters,
        ?string $search = null,
        int $limit = 50,
    ): array {
        $query = $this->scopedQuery($filters, $field);
        if ($limit < 1 || $limit > 100) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_option_limit');
        }
        if ($search !== null && (strlen($search) > 1020 || ! mb_check_encoding($search, 'UTF-8')
            || mb_strlen($search) > 255 || str_contains($search, "\0"))) {
            throw new InvalidArgumentException('platform-audit-database::audit.invalid_option_search');
        }

        $column = $field->value;
        if ($search !== null && $search !== '') {
            $wrapped = $query->getGrammar()->wrap($column);
            $literal = strtr($search, ['!' => '!!', '%' => '!%', '_' => '!_']);
            $query->whereRaw("$wrapped LIKE ? ESCAPE '!'", ['%'.$literal.'%']);
        }

        return $query->whereNotNull($column)->distinct()->orderBy($column)->limit($limit)->pluck($column)->all();
    }

    private function scopedQuery(AuditFilters $filters, ?AuditFilterField $omit = null): Builder
    {
        $publishers = $this->publishers->resolve();
        $query = $publishers->constrain($this->resourceScopedQuery());

        $values = [
            'package_name' => $filters->packageName,
            'action' => $omit === AuditFilterField::Action ? null : $filters->action,
            'subject_type' => $omit === AuditFilterField::SubjectType ? null : $filters->subjectType,
            'subject_id' => $filters->subjectId,
            'actor_type' => $omit === AuditFilterField::ActorType ? null : $filters->actor?->type,
            'actor_id' => $omit === AuditFilterField::ActorType ? null : $filters->actor?->id,
            'request_id' => $filters->requestId,
            'correlation_id' => $filters->correlationId,
            'operation_id' => $filters->operationId,
            'tenant_id' => $filters->tenantId,
        ];
        foreach ($values as $column => $value) {
            if ($value !== null) {
                $query->where($column, $value);
            }
        }

        $utc = new DateTimeZone('UTC');
        if ($filters->occurredFrom !== null) {
            $query->where('occurred_at', '>=', $filters->occurredFrom->setTimezone($utc)->format('Y-m-d H:i:s.u'));
        }
        if ($filters->occurredThrough !== null) {
            $query->where('occurred_at', '<=', $filters->occurredThrough->setTimezone($utc)->format('Y-m-d H:i:s.u'));
        }

        return $query;
    }

    private function resourceScopedQuery(): Builder
    {
        if (! $this->app->bound(AuditReadScope::class)) {
            throw new AuthorizationException('platform-audit-database::audit.scope_required');
        }

        $scope = $this->app->make(AuditReadScope::class);

        return $this->connection->resolve()->table(AuditConnection::TABLE)->where(static function (Builder $query) use ($scope): void {
            $scope->constrain($query);
            if ($query->wheres === []) {
                throw new AuthorizationException('platform-audit-database::audit.scope_required');
            }
        });
    }
}
