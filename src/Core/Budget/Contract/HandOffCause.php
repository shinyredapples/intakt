<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Contract;

// One case per account error that moves a call to the next account, because the design hands off for a spent account, one blocked at the vendor and one backing off alike.
enum HandOffCause: string
{
    case Limit = 'limit';
    case KeyRejected = 'key-rejected';
    case TemporaryFailure = 'temporary-failure';
}
