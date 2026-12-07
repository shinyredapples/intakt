<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

// For a Codex CLI that ran outside the app's own process, whose account error no platform sees.
interface CodexAccountErrors
{
    // True when the CLI's error was one of its account's and the account cooled down as in the app's own process; false for any other error, which leaves the account as it is.
    public function coolDownAfter(Account $account, string $error): bool;
}
