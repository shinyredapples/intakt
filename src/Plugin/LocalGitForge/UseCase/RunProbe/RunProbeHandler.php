<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\RunProbe;

use Intakt\Core\Platform\Contract\AsQueryHandler;
use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Review\Contract\RunProbe;

// Lives in the forge plugin because the commit is read from its repository, which the core modules may not reach.
#[AsQueryHandler]
final readonly class RunProbeHandler
{
    public function __construct(private ProbeRun $probes)
    {
    }

    public function __invoke(RunProbe $query): ProbeOutcome
    {
        return $this->probes->of($query);
    }
}
