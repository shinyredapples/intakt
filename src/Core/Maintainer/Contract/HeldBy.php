<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Contract;

// Written to the ledger, so a value is never renamed.
enum HeldBy: string
{
    case Finding = 'finding';
    case MissingApproval = 'missing_approval';
    case RedCheck = 'red_check';
}
