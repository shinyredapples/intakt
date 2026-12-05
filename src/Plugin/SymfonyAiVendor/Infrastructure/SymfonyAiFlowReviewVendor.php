<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\EveryKeyRejected;
use Intakt\Core\Ai\Contract\EveryProviderOut;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Maintainer\Contract\FlowReviewAnswer;
use Intakt\Core\Maintainer\Contract\FlowReviewer;
use Intakt\Core\Maintainer\Contract\FlowReviewRequest;
use Intakt\Plugin\Vendor\Contract\FlowReviewVendor;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Throwable;

#[AsAlias(FlowReviewVendor::class)]
final readonly class SymfonyAiFlowReviewVendor implements FlowReviewVendor
{
    // The standard tier, because the session reads one short report and counts nothing, which needs no strong model.
    public const Tier REVIEW_TIER = Tier::Standard;

    public function __construct(
        private TierInvoker $tiers,
        private FlowReviewer $reviewer,
        private UsageLedger $usage,
        private VendorAccountLimit $accounts,
    ) {
    }

    #[Override]
    public function review(FlowReviewRequest $request): ?FlowReviewAnswer
    {
        $answering = $this->answering($request->project);

        return $this->accounts->run($answering->provider, fn (): ?FlowReviewAnswer => $this->answerOn($answering, $this->usage->reserve($request->project, new AnsweringTier(self::REVIEW_TIER, $answering)), $request));
    }

    private function answering(string $project): ResolvedModel
    {
        try {
            return $this->tiers->answering($project, self::REVIEW_TIER);
        } catch (EveryAccountCoolingDown|EveryProviderOut|EveryKeyRejected $out) {
            throw TypedProviderFailure::of($out);
        }
    }

    private function answerOn(ResolvedModel $answering, UsageReservation $reservation, FlowReviewRequest $request): ?FlowReviewAnswer
    {
        $platform = new TierRoutedPlatform($this->tiers, $answering);

        try {
            $answer = $this->reviewer->review($request, $platform, $answering->model);
            // Boundary: leaves the call unsettled and rethrows it typed, because any provider failure must reach the caller as a vendor failure.
        } catch (Throwable $failure) {
            $this->usage->leaveUnsettled($reservation, $failure, ...$platform->rounds());

            throw TypedProviderFailure::of($failure);
        }

        $this->usage->settle($reservation, ...$platform->rounds());

        return $answer;
    }
}
