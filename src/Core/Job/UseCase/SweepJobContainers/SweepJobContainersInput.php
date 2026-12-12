<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\SweepJobContainers;

use Intakt\Core\Job\Infrastructure\SweepScope;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// the console builds this object per run for #[MapInput], so the container has no reason to hold it
#[Exclude]
final class SweepJobContainersInput
{
    #[Option('Also remove the job resources made before installs labeled them; run it once after every install on this Docker Engine runs this version')]
    public bool $legacy = false;

    public function scope(): SweepScope
    {
        return $this->legacy ? SweepScope::WithUnlabeled : SweepScope::ThisInstall;
    }
}
