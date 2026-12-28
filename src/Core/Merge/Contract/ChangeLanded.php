<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\Contract;

use DateTimeImmutable;
use Intakt\Core\Platform\Contract\CommandMessage;

// Queued in the transaction that records the landing, so what follows a landing is neither lost nor done for a head that never reached main. It names the reviewed head and not always the commit on main, because a head behind main lands as its merge of main, which no review names.
final readonly class ChangeLanded implements CommandMessage
{
    public function __construct(
        public string $project,
        public string $change,
        public string $reviewedHead,
        public DateTimeImmutable $landedAt,
        // Null when a person handed the head over. Read it through ??, because a message the release before queued comes back without it.
        public ?string $sentByRound = null,
    ) {
    }
}
