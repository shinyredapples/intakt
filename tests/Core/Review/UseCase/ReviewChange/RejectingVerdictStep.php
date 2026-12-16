<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// Marks every finding reject, because a round must show that a rejected P1 stays on the act list.
final readonly class RejectingVerdictStep implements Vendor
{
    public function __construct(private Vendor $reviewers)
    {
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        return $this->reviewers->review($project, $tier, $request);
    }

    #[Override]
    public function verdictStep(string $project, VerdictStepRequest $request): VerdictStepCall
    {
        return new VerdictStepCall(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Reject), $request->findings));
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->reviewers->mapsAModelTo($project, $tier);
    }
}
