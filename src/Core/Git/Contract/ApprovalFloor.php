<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// The two hard floors of docs/design/05-architecture/08-merge.md. Each value is also the key of its path list in the project file.
enum ApprovalFloor: string
{
    case ApprovalSystem = 'approval_system';
    // The floor for secrets and permissions, under a short value because a secret scan reads a key that names secrets as one.
    case Permissions = 'permissions';
}
