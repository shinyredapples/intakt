<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictStepCall;
use Intakt\Core\Review\Contract\VerdictStepRequest;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Override;

// The vendor of the test environment, so a journey's review round ends on an install that holds no key and never reaches a provider.
final readonly class JourneyVendor implements Vendor
{
    // A proof per tier, so a two-tier panel on a test install shows both proofs and a light reviewer shows an approval without one, as an API-key reviewer's.
    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $approval = new Verdict(Decision::Approve, [], [], []);

        return new VendorReview(match ($tier) {
            Tier::Strong => $approval->provedBy(ApprovalProof::ChangeCited),
            Tier::Standard => $approval->provedBy(ApprovalProof::CheckoutRead),
            Tier::Light => $approval,
        });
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
