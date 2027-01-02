<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Intakt\Core\Watcher\Contract\ProtectedAskState;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;

// Where a head's request stands, with the approval it rests on, because a clean merge of main keeps an approval only until a newer answer ends it. No approval beside an approved state is an older release's, which names no time.
final readonly class HeadAnswer
{
    public function __construct(
        public ProtectedAskState $state,
        public ?OwnerHeadDecision $approval = null,
    ) {
    }

    public function isApproval(): bool
    {
        return ProtectedAskState::Approved === $this->state;
    }
}
