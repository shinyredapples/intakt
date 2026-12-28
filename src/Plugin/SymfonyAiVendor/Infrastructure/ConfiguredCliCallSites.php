<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\Infrastructure;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\PanelNotConfigured;
use Intakt\Core\Review\Contract\Panels;
use Intakt\Plugin\Vendor\Contract\EscalationReviews;
use Intakt\Plugin\Vendor\Contract\Vendor;

// Reviewers follow JobReviews, because it sends a review to a job whenever the install names an engine, and the other callers build their platform in Intakt's own process, because they have no job to go to.
final readonly class ConfiguredCliCallSites implements CliCallSites
{
    public function __construct(
        private TierResolver $tiers,
        private Panels $panels,
        private ContainerEngine $engine,
    ) {
    }

    public function of(string $project, Tier $tier): array
    {
        if (!$this->mapsToACli($project, $tier)) {
            return [];
        }

        return [...$this->reviewers($project, $tier), ...$this->inProcess($tier)];
    }

    public function sendsReviewersToAJob(string $project, Tier $tier): bool
    {
        return array_any($this->reviewers($project, $tier), static fn (CliCallSite $site): bool => CliCallLocation::ReviewJob === $site->location);
    }

    private function mapsToACli(string $project, Tier $tier): bool
    {
        try {
            return null !== $this->tiers->configured($project, $tier)->provider->cliCommand();
        } catch (TierResolutionFailure) {
            return false;
        }
    }

    /**
     * @return list<CliCallSite>
     */
    private function reviewers(string $project, Tier $tier): array
    {
        try {
            $reviewers = $this->panels->reachableReviewers($project);
        } catch (PanelNotConfigured) {
            return [];
        }

        $location = $this->reviewLocation();
        $sites = [];

        foreach ($reviewers as $reviewer) {
            if ($reviewer->model->tier === $tier) {
                $sites[$reviewer->role->name] = new CliCallSite('reviewer '.$reviewer->role->name, $location);
            }
        }

        return array_values($sites);
    }

    private function reviewLocation(): CliCallLocation
    {
        if ($this->engine->isRefused()) {
            return CliCallLocation::Refused;
        }

        return $this->engine->isLeftEmpty() ? CliCallLocation::InProcess : CliCallLocation::ReviewJob;
    }

    /**
     * @return list<CliCallSite>
     */
    private function inProcess(Tier $tier): array
    {
        $callers = array_keys(array_filter([
            'judge' => Vendor::VERDICT_STEP_TIER,
            'sizing' => SymfonyAiSizingVendor::SIZING_TIER,
            'escalation review' => EscalationReviews::TIER,
        ], static fn (Tier $callerTier): bool => $callerTier === $tier));

        return array_map(static fn (string $caller): CliCallSite => new CliCallSite($caller, CliCallLocation::InProcess), $callers);
    }
}
