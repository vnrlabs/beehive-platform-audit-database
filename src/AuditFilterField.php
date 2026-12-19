<?php

declare(strict_types=1);

namespace VnrLabs\Beehive\PlatformAuditDatabase;

enum AuditFilterField: string
{
    case Action = 'action';
    case SubjectType = 'subject_type';
    case ActorType = 'actor_type';
}
