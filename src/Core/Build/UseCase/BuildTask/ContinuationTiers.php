<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\BuildTask;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Build\UseCase\RunBuildJob\BuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\RunBuildJob;
use Intakt\Core\Build\UseCase\RunBuildJob\UnsupportedBuildProvider;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The project's tiers a build may go on with after a limit: the one the routing chose and every stronger one, because a cheaper model than the routing asked for does not fit the job. A provider none of them maps is not in here, so its accounts are never ranked.
#[Exclude]
final readonly class ContinuationTiers
{
    /**
     * @param array<string, Tier> $tiers
     */
    private function __construct(private array $tiers)
    {
    }

    public static function of(RunBuildJob $builds, BuildJob $job): self
    {
        $tiers = [];

        foreach ($job->tier->andStronger() as $tier) {
            // Passed over, because a tier no build can run on takes nothing from the others.
            try {
                $provider = $builds->providerFor($job->project, $tier);
            } catch (TierResolutionFailure|UnsupportedBuildProvider) {
                continue;
            }

            // The first tier of a provider stays, because the cheapest one that fits comes first.
            $tiers[$provider->value] ??= $tier;
        }

        return new self($tiers);
    }

    // By their cheapest fitting tier, because the ranking breaks a tie by the order it is given.
    /**
     * @return list<Provider>
     */
    public function providers(): array
    {
        return array_map(Provider::from(...), array_keys($this->tiers));
    }

    public function tierOf(AccountLogin $login): Tier
    {
        return $this->tiers[$login->account->provider->value];
    }
}
