<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use DateTimeImmutable;

interface HeadJudgments
{
    // When the newest judgment of exactly this commit took back that it may merge, null while none did; the time, because a person may still hand the head to landing after it. One that is lost or cannot be read counts as taking it back, because it may be the hand-over.
    public function mergeWithdrawnAt(string $project, string $change, string $head): ?DateTimeImmutable;
}
