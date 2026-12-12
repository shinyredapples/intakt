<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Review\Contract\RoundPublished;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Uid\Uuid;

// The board pushes again on a publication, because a judged card changes column only once the verdict is published, after the round's last update.
#[AsEventListener]
final readonly class BoardOnRoundPublished
{
    public function __construct(
        private LiveBoardHeadline $headline,
    ) {
    }

    public function __invoke(RoundPublished $published): void
    {
        $this->headline->publishLatest(Uuid::fromString($published->roundId));
    }
}
