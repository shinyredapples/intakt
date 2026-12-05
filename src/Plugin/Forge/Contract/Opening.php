<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Backed by the text the push records, because the watcher reads it back from the ledger: docs/architecture/handed-to-intakt.md
enum Opening: string
{
    case Created = 'created';
    case Updated = 'updated';
    // Apart from Created, because the bot account that opened the pull request is shared by every install of the App, so an update does not say this install created it; apart from Updated, because readers take that as someone else's pull request.
    case UpdatedOwn = 'updated_own';
}
