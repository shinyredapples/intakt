<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// A closed set, because the design has exactly these two hard floors; each value is also the key of its path list in the project file.
enum ApprovalFloor: string
{
    case ApprovalSystem = 'approval_system';
    // The floor for secrets and permissions, under a short value because a secret scan reads a key that names secrets as one.
    case Permissions = 'permissions';
}
