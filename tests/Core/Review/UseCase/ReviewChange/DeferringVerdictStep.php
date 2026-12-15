<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\DecidedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Mark;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// Defers every P3 and marks every other finding act, because a round must show that a reviewer whose P3 findings are all deferred approves with follow-ups.
final readonly class DeferringVerdictStep implements Vendor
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
        return new VerdictStepCall(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Severity::P3 === $finding->severity ? Mark::Defer : Mark::Act), $request->findings));
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->reviewers->mapsAModelTo($project, $tier);
    }
}
