<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

enum OwnerDecisionKind: string
{
    case Approval = 'approval';
    case Changes = 'changes';
}
