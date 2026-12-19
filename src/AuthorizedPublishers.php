<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use Illuminate\Database\Query\Builder;

/** @internal */
final readonly class AuthorizedPublishers
{
    /** @param list<string> $names */
    public function __construct(public array $names, public bool $all) {}

    public function constrain(Builder $query): Builder
    {
        return $this->all ? $query : $query->whereIn('package_name', $this->names);
    }
}
