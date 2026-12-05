<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\AgentSession;

final readonly class ReviewRequest
{
    public function __construct(
        public Checkout $checkout,
        public ReviewBrief $brief,
        public ReviewerConversation $conversation,
        // Only a round's reviewer step has one, because only its step stores the id and can resume it.
        public ?AgentSession $agentSession = null,
    ) {
    }
}
