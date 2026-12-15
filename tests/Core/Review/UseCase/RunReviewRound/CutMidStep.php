<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\Evidence;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// Answers as the vendor does for a command-line agent that exited before its final result: Intakt's blocked verdict for a cut stream, not a throw; the step runs first, so a test forces what happens while the agent runs.
final readonly class CutMidStep implements Vendor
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

        return new VendorReview(Verdict::incompleteStream('The Claude Code stream ended before its final result: exit code 143.', new Evidence('the call to claude_code, model sonnet', 'cut by: process')));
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
