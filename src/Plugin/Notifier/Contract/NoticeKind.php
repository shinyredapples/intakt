<?php

declare(strict_types=1);

namespace Intakt\Plugin\Notifier\Contract;

// Set where the event is raised, never inferred from its text; only an owner notice is pushed (docs/design/05-architecture/13-dashboard.md#notices-and-waiting-on-you).
enum NoticeKind: string
{
    case Owner = 'owner';
    case Maintainer = 'maintainer';
    case Info = 'info';
}
