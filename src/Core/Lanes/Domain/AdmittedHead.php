<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Domain;

use DateTimeImmutable;

// A head the lane admitted and left queued, with the due time its admission wrote, because the take checks that time too: an admission that a later turn or a postponement overtook takes nothing.
final readonly class AdmittedHead
{
    public function __construct(
        public ReviewLaneHead $head,
        public HeadLook $look,
        public DateTimeImmutable $dueAt,
    ) {
    }
}
