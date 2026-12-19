<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

// Asked on every watcher pass of a project, because a head handed over at the review cycle limit before its publication was built, or whose publication was cut off, still waits for its answer and no push will come to bring it.
interface CycleHandOverCatchUp
{
    public function catchUpIn(string $project): void;
}
