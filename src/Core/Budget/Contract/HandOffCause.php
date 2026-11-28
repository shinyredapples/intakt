<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// The three account errors that move a call to the next account (a spent account, one blocked at the vendor, one backing off), as the design names the hand-off's causes.
enum HandOffCause: string
{
    case Limit = 'limit';
    case KeyRejected = 'key-rejected';
    case TemporaryFailure = 'temporary-failure';
}
