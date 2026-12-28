<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\Land;

use DateTimeImmutable;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Review\Contract\HeadJudgments;

// The queue keeps a head while it is reviewed again, so landing asks whether a judgment since then took the head's `merge` back.
final readonly class NewerJudgment
{
    public function __construct(
        private HeadJudgments $judgments,
        private LandingSlots $slots,
    ) {
    }

    // Only one stored since the head was ready, because a person who hands the head over after the judgment has decided over it. Equal times refuse, because both are kept in whole seconds and the judgment may be the later one.
    public function withdraws(Land $land): bool
    {
        $readyAt = $this->slots->readyAtOf($land->project, $land->change, $land->head);
        $withdrawnAt = $this->judgments->mergeWithdrawnAt($land->project, $land->change, $land->head);

        return $readyAt instanceof DateTimeImmutable && $withdrawnAt instanceof DateTimeImmutable && $withdrawnAt >= $readyAt;
    }
}
