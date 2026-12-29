<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\AccountChoice;
use Intakt\Core\Ai\Contract\AgentSession;

final readonly class ReviewRequest
{
    public function __construct(
        public Checkout $checkout,
        public ReviewBrief $brief,
        public ReviewerConversation $conversation,
        // Only a round's reviewer step has one, because only its step stores the id and can resume it.
        public ?AgentSession $agentSession = null,
        // Null on an install without a container engine, because such an install reviews in the app's own process.
        public ?JobReview $job = null,
        // Set by a round only once its other reviewers are settled, because a substitute beside a rejection reviews for nothing; a request outside a round has no others to wait for.
        public Substitution $substitution = Substitution::Allowed,
        // Only a catch-up review has one, because only its retry must run on another account than the run before it.
        public ?AccountChoice $accounts = null,
    ) {
    }
}
