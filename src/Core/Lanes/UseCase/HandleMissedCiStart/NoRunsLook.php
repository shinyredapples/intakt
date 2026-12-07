<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\HandleMissedCiStart;

use DateTimeImmutable;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;

// A look that found no CI run, with the number it took before its read, because only the look that started last may hand the head over.
final readonly class NoRunsLook
{
    public function __construct(
        public ReviewLaneHead $head,
        public int $number,
        public DateTimeImmutable $at,
    ) {
    }
}
