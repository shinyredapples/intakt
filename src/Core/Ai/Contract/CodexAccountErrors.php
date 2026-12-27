<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use DateTimeImmutable;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\RateLimitExceededException;

// Needed because no platform sees the account error of a Codex CLI that ran outside the app's own process, such as in a review job.
interface CodexAccountErrors
{
    // Typed as a platform fails for the same error, so the caller's failure takes the same way to another account, a substitute or a wait. Null when the message is no account error or its cooldown was not stored, because a reviewer that starts again would then meet the same account at once. The job's start goes along, because a spent plan's message can name a time without its day (issue #6086).
    public function coolDownAfter(Account $account, string $error, DateTimeImmutable $jobStartedAt): RateLimitExceededException|AuthenticationException|EveryAccountCoolingDown|null;

    // For an account a rejection has taken out already, such as a refused refresh of its login: typed and null as above, so it moves or waits like a lost login the CLI reports.
    public function rejectionOfTakenOut(Account $account): AuthenticationException|EveryAccountCoolingDown|null;

    // The host and port of the CLI's own login refresh as a proxy's CONNECT names them, because a job's egress refuses that refresh, and its refusal means the access token in the job expired, which no cooldown but a refresh mends.
    public function refreshTarget(): string;
}
