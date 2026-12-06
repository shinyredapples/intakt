<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

interface InterruptedSteps
{
    /**
     * Only the steps whose current interruption has no step_resumed row yet, so a step that waits for its worker is not resumed twice.
     *
     * @return list<InterruptedStep>
     */
    public function waiting(): array;
}
