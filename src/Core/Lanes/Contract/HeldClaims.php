<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

interface HeldClaims
{
    // True only while that slot holds that task, so a build queued for a claim released in the meantime builds nothing.
    public function holds(string $project, int $task, int $slot): bool;
}
