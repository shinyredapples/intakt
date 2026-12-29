<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class RecordedRun
{
    public function __construct(
        // Null for a row this release cannot read, because the run still counts.
        public ?CatchUpEnded $ended,
        public DateTimeImmutable $recordedAt,
    ) {
    }
}
