<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

// Unlabeled resources predate the install label; during an upgrade they may belong to an older install on the same engine, so only the owner's explicit sweep takes them.
enum SweepScope: string
{
    case ThisInstall = 'this-install';
    case WithUnlabeled = 'with-unlabeled';
}
