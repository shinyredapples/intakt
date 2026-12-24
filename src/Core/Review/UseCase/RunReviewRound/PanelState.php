<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\Uid\Uuid;

// Where the reviewers of one round stand together, as stored when it was read.
final readonly class PanelState
{
    public function __construct(
        public Uuid $roundId,
        public string $checkoutRoot,
        public bool $endedWithReplacedHead,
        public bool $everyReviewerFinished,
    ) {
    }
}
