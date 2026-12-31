<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Platform\Contract\CommandMessage;
use Intakt\Plugin\Forge\Contract\CommitId;

// Sent when a verdict shows that a protected head needs the owner, with the head the verdict judged, because the class or disagreement says nothing of a later one. The security review's sessions (docs/plan.md, T79) send it for their disagreement.
final readonly class AskAboutVerdict implements CommandMessage
{
    public function __construct(
        public string $roundId,
        public CommitId $head,
        public VerdictNeed $need,
        // None for the security review, because no reviewer's role judged it.
        public ?string $role = null,
        // The judge's own words, so untrusted text.
        public ?string $reason = null,
    ) {
    }

    public function withoutReason(): self
    {
        return clone($this, ['reason' => null]);
    }
}
