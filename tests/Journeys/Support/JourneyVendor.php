<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Judgement;
use Intakt\Core\Review\Contract\JudgeRequest;
use Intakt\Core\Review\Contract\ReviewRequest;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use InvalidArgumentException;
use Override;

// The vendor of the test environment, so a journey's review round ends on an install that holds no key and never reaches a provider.
final readonly class JourneyVendor implements Vendor
{
    /**
     * @var array<string, ApprovalProof>
     */
    private array $proofs;

    // As "tier=proof" pairs separated by commas, such as "standard=checkout-read,strong=change-cited", so an install can show each proof an approval carries without a CLI reviewer; empty gives approvals without one.
    public function __construct(string $proofs = '')
    {
        $this->proofs = $this->proofsOf($proofs);
    }

    #[Override]
    public function review(string $project, Tier $tier, ReviewRequest $request): VendorReview
    {
        $approval = new Verdict(Decision::Approve, [], [], []);
        $proof = $this->proofs[$tier->value] ?? null;

        return new VendorReview(null === $proof ? $approval : $approval->provedBy($proof));
    }

    #[Override]
    public function judge(string $project, JudgeRequest $request): Judgement
    {
        return Judgement::everyBlockingFindingActs($request->findings);
    }

    #[Override]
    public function mapsAModelTo(string $project, Tier $tier): bool
    {
        return true;
    }

    /**
     * @return array<string, ApprovalProof>
     */
    private function proofsOf(string $pairs): array
    {
        $proofs = [];

        foreach (array_filter(explode(',', $pairs), static fn (string $pair): bool => '' !== trim($pair)) as $pair) {
            [$tier, $proof] = array_pad(array_map(trim(...), explode('=', $pair, 2)), 2, '');
            $proofs[Tier::tryFrom($tier)?->value ?? throw new InvalidArgumentException('Unknown tier in the journey proofs: '.$pair)] = ApprovalProof::tryFrom($proof) ?? throw new InvalidArgumentException('Unknown proof in the journey proofs: '.$pair);
        }

        return $proofs;
    }
}
