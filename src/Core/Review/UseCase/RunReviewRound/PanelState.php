<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\Uuid;

// A value and not the loaded round, because other workers move its reviewers meanwhile and each look must read them anew.
#[Exclude]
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
