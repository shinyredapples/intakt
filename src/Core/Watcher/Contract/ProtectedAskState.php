<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

enum ProtectedAskState
{
    case Open;
    case Approved;
}
