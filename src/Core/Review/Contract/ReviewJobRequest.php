<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Platform\Contract\HeldCredentialSpans;
use Intakt\Core\Platform\Contract\RedactedSpans;
use Intakt\Core\Platform\Contract\Redaction;

final readonly class ReviewJobRequest
{
    public function __construct(
        public string $project,
        // A clone at the head with a .git folder of its own, never a worktree, because the job's script refuses any other checkout.
        public string $checkout,
        public string $head,
        // The panel reviewer's role name, so two reviewers of one head run as two jobs.
        public string $reviewer,
        public ResolvedModel $model,
        // Passed to the CLI as it is, so untrusted text in it is fenced by whoever writes it.
        public string $prompt,
        // Null only for a run whose CLI needs none, because a job is given the login of the account it runs on and no other.
        public ?AccountLogin $login = null,
    ) {
    }

    // Only the login's value, not the other shapes of a log line, because a cut header in the answer could take the verdict with it; they are redacted where the verdict is stored.
    public function withoutLogin(string $text): string
    {
        if (!$this->login instanceof AccountLogin) {
            return $text;
        }
        $spans = new HeldCredentialSpans()->in($text, $this->login->token());

        // A failed match would leave the rest unredacted, so nothing of the text goes on.
        return $spans instanceof RedactedSpans ? $spans->replacedIn($text) : Redaction::MARKER;
    }
}
