<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Git\Contract\ProtectedChanges;
use Intakt\Core\Review\Contract\AskAboutVerdict;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;

final readonly class OwnerAsk
{
    public function __construct(
        public ProtectedChanges $changes,
        public OutcomeCause $cause,
        public OwnerAskStep $step,
        public PublishedVerdict $verdict,
        // None for the request at the end, because no single verdict raised it, unless the forge already shows one that a verdict raised.
        public ?AskAboutVerdict $raisedBy = null,
    ) {
    }
}
