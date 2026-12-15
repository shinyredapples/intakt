<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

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

// Marks every finding act, a P3 too, because only a judge that keeps a P3 puts it on the published act list, and a publication must show that an owner P3 there leaves nothing open for the owner.
final readonly class ActOnEveryFindingStep implements Vendor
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
        return new VerdictStepCall(array_map(static fn (Finding $finding): DecidedFinding => new DecidedFinding($finding->id, Mark::Act), $request->findings));
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return $this->reviewers->mapsAModelTo($project, $tier);
    }
}
