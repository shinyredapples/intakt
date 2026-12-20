<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// Needed because no platform sees the account error of a Codex CLI that ran outside the app's own process, such as in a review job.
interface CodexAccountErrors
{
    // A bool, because the caller stops at the first error that cooled the account, so one failure cools it once.
    public function coolDownAfter(Account $account, string $error): bool;

    // The host and port of the CLI's own login refresh as a proxy's CONNECT names them, because a job's egress refuses that refresh, and its refusal means the access token in the job expired, which no cooldown but a refresh mends.
    public function refreshTarget(): string;
}
