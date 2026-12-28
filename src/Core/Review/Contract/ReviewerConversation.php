<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Uid\AbstractUid;
use Symfony\Component\Uid\TimeBasedUidInterface;
use Symfony\Component\Uid\Uuid;

// One reviewer role in one round, so two reviewers of a round never share what the model was told.
#[Exclude]
final readonly class ReviewerConversation
{
    public function __construct(
        public string $rolePrompt,
        public AbstractUid&TimeBasedUidInterface $id,
        public ?Uuid $round = null,
        // The id the ledger records for the reviewer, apart from the conversation's, because a stop request names the reviewer and a retry starts a new conversation.
        public ?Uuid $reviewerId = null,
        // Set on a retry, because the live view shows the reviewer under the same place and must replace what the first try streamed there.
        public bool $askedAgain = false,
        // Set on the retry after a changes or blocked answer that named no finding, because a reviewer asked again in the same words tends to answer the same way.
        public bool $askedToNameFindings = false,
        // Carried by every retry, because a retry in the code lane would show the Technical writer the code rules instead of its own.
        public ReviewLane $lane = ReviewLane::Code,
        // Set on the retry after an approval Intakt refused as unread, because the reviewer judged the change from the prompt alone and would again.
        public bool $askedToReadFirst = false,
        // Set on the retry after a Codex job's approval Intakt refused as uncited, because that job has no tool that reads a file and a cited changed line is its only proof.
        public bool $askedToCite = false,
        // Set instead of the round on a catch-up review, because its round is judged: no live view, stop request or cost of that round may count this run.
        public ?Uuid $catchUp = null,
    ) {
    }

    // What the review server's credential names, so its tools read the head of the round or the landed change of the catch-up, and never the other.
    public function reads(): ?Uuid
    {
        return $this->round ?? $this->catchUp;
    }

    // The retry's conversation under a new id, because the store refuses a second start under the first one; what the first try was told is not carried over.
    public function askedAgainAs(AbstractUid&TimeBasedUidInterface $id): self
    {
        return clone($this, ['id' => $id, 'askedAgain' => true, 'askedToNameFindings' => false, 'askedToReadFirst' => false, 'askedToCite' => false]);
    }

    public function toldToCite(): self
    {
        return clone($this, ['askedToCite' => true]);
    }

    public function toldToNameFindings(): self
    {
        return clone($this, ['askedToNameFindings' => true]);
    }

    public function toldToReadFirst(): self
    {
        return clone($this, ['askedToReadFirst' => true]);
    }
}
