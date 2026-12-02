<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Contract;

use Intakt\Core\Ai\Contract\Tier;

interface BuildRouting
{
    // Here too, because the Settings page shows the default tier.
    public const Tier DEFAULT_TIER = Tier::Standard;

    /**
     * @throws BuildRoutingNotConfigured
     */
    public function tierFor(string $project, BuildFacts $facts): TierChoice;
}
