<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

use Illuminate\Database\Query\Builder;

interface AuditReadScope
{
    /** Add tenant and resource WHERE predicates derived from the trusted operator context. */
    public function constrain(Builder $query): void;
}
