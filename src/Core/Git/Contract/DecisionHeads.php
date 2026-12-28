<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use NoDiscard;

interface DecisionHeads
{
    // Null when a part of the head could not be read, because a decision is neither asked nor passed over on a guess.
    #[NoDiscard]
    public function of(string $project, string $head): ?HeadDecisionContent;
}
