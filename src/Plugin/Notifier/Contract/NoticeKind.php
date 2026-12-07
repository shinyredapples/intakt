<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

// Set where the event is raised, never inferred from its text, because only an owner notice is pushed and a guessed kind would wake the owner for nothing.
enum NoticeKind: string
{
    case Owner = 'owner';
    case Maintainer = 'maintainer';
    case Info = 'info';
}
