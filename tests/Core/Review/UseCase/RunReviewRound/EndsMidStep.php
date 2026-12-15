<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;
use RuntimeException;

// A command-line agent whose process ends mid-step without a result; the step runs first, so a test forces what happens while the agent runs (a session starts, the network goes).
final readonly class EndsMidStep implements Vendor
{
    /**
     * @param Closure(ReviewRequest): void $midStep
     */
    public function __construct(
        private Closure $midStep,
    ) {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        ($this->midStep)($request);

        throw new RuntimeException('the agent process exited with code 1');
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return VerdictStepCall::everyBlockingFindingActs($request->findings);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }
}
