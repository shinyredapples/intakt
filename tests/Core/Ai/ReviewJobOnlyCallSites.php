<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;

// Every tier has a caller in Intakt's own process as the container wires it, so a start test can make a tier that only review jobs call only by dropping those callers for the tier it names.
final readonly class ReviewJobOnlyCallSites implements CliCallSites
{
    public function __construct(
        private CliCallSites $wired,
        private ?string $tier,
    ) {
    }

    public function of(string $project, Tier $tier): array
    {
        $sites = $this->wired->of($project, $tier);

        if ($tier->value !== $this->tier) {
            return $sites;
        }

        return array_values(array_filter($sites, static fn (CliCallSite $site): bool => CliCallLocation::InProcess !== $site->location));
    }

    public function sendsReviewersToAJob(string $project, Tier $tier): bool
    {
        return $this->wired->sendsReviewersToAJob($project, $tier);
    }
}
