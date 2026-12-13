<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Reads the claim and writes the mark at the forge, because the claim lives in a label only an account with write access may set, and the mark is a label on the issue and its pull request (docs/design/05-architecture/08-merge.md#blockers).
interface BlockerMarks
{
    // Only a claim an account with write access applied, because anyone may label an issue and a blocker is put ahead of other work. Empty for a task that is closed or claims no gate.
    /**
     * @return list<FixClaim>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    #[NoDiscard('a claim nobody reads marks no blocker')]
    public function claimsOf(string $project, int $task): array;

    // The pull request first and the issue last, because the issue's mark is what tells the next tick that both are marked.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function mark(string $project, Blocker $blocker): void;
}
