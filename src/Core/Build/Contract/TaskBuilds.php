<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use NoDiscard;

interface TaskBuilds
{
    // Says whether the build started, because a build lane slot that gets a build back unstarted takes the next task instead of idling.
    #[NoDiscard('a slot must know whether the build started')]
    public function build(TaskBuildOrder $order): TaskBuildEnd;
}
