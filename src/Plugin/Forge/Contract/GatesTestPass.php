<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Unknown is a case of its own, because a check that stopped before its tests must not read as one that ran or skipped the pass.
enum GatesTestPass: string
{
    case Ran = 'ran';
    case Skipped = 'skipped';
    case InAnotherJob = 'in_another_job';
    case Unknown = 'unknown';
}
