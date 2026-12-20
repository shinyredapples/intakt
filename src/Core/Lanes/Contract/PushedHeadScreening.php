<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Contract;

enum PushedHeadScreening
{
    // Measured, and within the project's review size limit.
    case Within;
    // Past the split tier: handed over to the Maintainer for a split, so no build, review or hold follows.
    case PastSplitTier;
    // The forge could not give the whole change of exactly this head, so nothing may start on it yet.
    case Unread;

    public function mayProceed(): bool
    {
        return self::Within === $this;
    }
}
