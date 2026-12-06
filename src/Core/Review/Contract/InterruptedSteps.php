<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

// A contract, because the watcher resumes the steps once the network is back, while only Review knows which reviewers wait and how to deliver one again.
interface InterruptedSteps
{
    /**
     * @return list<InterruptedStep>
     */
    public function waiting(): array;

    public function resume(InterruptedStep $step): void;
}
