<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// Defer and reject apply to a P3 and to a finding of any severity about an unchanged line, because an old defect the change does not affect must not block it; any other P1 or P2 must always reach the builder.
enum Mark: string
{
    case Act = 'act';
    case Defer = 'defer';
    case Reject = 'reject';
}
