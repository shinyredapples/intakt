<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\OverrideCeiling;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Override;

// Runs the other worker's commit on the decision's first usage read, so it lands after the command read the back-off positions and before it writes.
final class AnotherWorkerBacksOffDuringTheDecision implements MeasuredUse
{
    private bool $done = false;

    /**
     * @param Closure(): void $backOff
     */
    public function __construct(
        private readonly MeasuredUse $inner,
        private readonly Closure $backOff,
    ) {
    }

    #[Override]
    public function record(WindowReading $reading): ReadingOutcome
    {
        return $this->inner->record($reading);
    }

    #[Override]
    public function of(Account $account, UsageWindow $window, ?DateTimeImmutable $at = null): ?WindowUse
    {
        if (!$this->done) {
            $this->done = true;
            ($this->backOff)();
        }

        return $this->inner->of($account, $window, $at);
    }
}
