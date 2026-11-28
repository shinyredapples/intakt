<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Contract;

// Apart from a failure, because a close another run holds or a person undid is no fault and is not tried as one.
enum CloseOutcome: string
{
    case Closed = 'closed';
    case Busy = 'busy';
    case Reopened = 'reopened';
}
