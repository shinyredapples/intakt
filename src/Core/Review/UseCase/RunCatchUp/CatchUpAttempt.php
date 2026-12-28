<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use Intakt\Core\Review\Contract\CatchUpDue;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The due catch-up with the account its next run must avoid, because the room check and the review must both keep off it.
#[Exclude]
final readonly class CatchUpAttempt
{
    public function __construct(
        public CatchUpDue $due,
        // The failed run's account key for the retry; null for a first run, for one the Maintainer asked for and after a run that named no account, because none of them has one to avoid.
        public ?string $except = null,
    ) {
    }
}
