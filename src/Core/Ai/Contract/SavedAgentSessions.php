<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use DateTimeImmutable;

// The transcripts the subscription CLIs save for a resumable step hold the prompt, the diff and untrusted text, so they expire like the stored conversations.
interface SavedAgentSessions
{
    public function deleteLastChangedBefore(DateTimeImmutable $cutoff): void;
}
