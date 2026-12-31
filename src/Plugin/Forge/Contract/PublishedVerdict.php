<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use InvalidArgumentException;

// An error carries at most an explanation without a verdict block, because the comment's verdict is only ever approve or changes. The owner asks are comments of their own, so a retry whose review comment is already on the forge still posts an ask the earlier try did not carry.
final readonly class PublishedVerdict
{
    public function __construct(
        public CommitId $head,
        public HeadStatus $status,
        public string $description,
        public ?string $comment,
        public ReviewToken $token,
        public CommentBodies $ownerAsks = new CommentBodies(),
        // The findings an approval leaves open, for the forge's own section of the pull request text, so a reader of the pull request sees them beside the approval; null leaves the text as it is.
        public ?string $openFindings = null,
        public StatusPublication $statusPublication = StatusPublication::Always,
        public HeadCondition $headCondition = HeadCondition::Any,
        // Set for a question, because it is marked by the decision in place of the head.
        public ?string $askedDecision = null,
        // The SHA-256 that names the verdict behind a request, posted with it, so a request whose ledger line failed is recorded for the verdict it quotes.
        public ?string $raisedBy = null,
    ) {
        if ('' === trim($description)) {
            throw new InvalidArgumentException('A published verdict has a description.');
        }

        if (null !== $comment && '' === trim($comment)) {
            throw new InvalidArgumentException('A published verdict\'s comment is not blank.');
        }

        if (null !== $openFindings && '' === trim($openFindings)) {
            throw new InvalidArgumentException('A published verdict\'s open findings are not blank.');
        }
    }

    public function onlyWhileCurrent(): self
    {
        return clone($this, ['headCondition' => HeadCondition::MustBeCurrent]);
    }

    public function asking(CommentBodies $ownerAsks, ?string $raisedBy): self
    {
        return clone($this, ['ownerAsks' => $ownerAsks, 'raisedBy' => $raisedBy]);
    }

    // A copy and not a constructor argument, so a caller names the choice without counting the optional arguments before it.
    public function withoutRepeatingItsStatus(): self
    {
        return clone($this, ['statusPublication' => StatusPublication::UnlessPublished]);
    }

    // A list of none or one, so a forge posts what is there without a branch of its own; not redacted again, because its author redacts each line alone and a pass over the whole text could carry a redaction with no end into the verdict block.
    public function comments(): CommentBodies
    {
        return null === $this->comment ? new CommentBodies() : new CommentBodies($this->comment);
    }
}
