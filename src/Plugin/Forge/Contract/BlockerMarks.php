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

    // Written again on every tick that confirms the claim, because a mark already on the issue may have been put there by hand and so says nothing about the pull request; adding a label it already holds changes nothing.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    // A pull request marked whose issue then refused the mark leaves the issue mark owed, so finishOwed() makes it on a later tick whatever main's CI says then.
    public function mark(string $project, Blocker $blocker): void;

    // Called on every tick before main's CI is read, because the pair must not stay split when main turns green before the next tick confirms the claim.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function finishOwed(string $project): void;
}
