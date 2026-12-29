<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

use NoDiscard;

// Booting a head runs its code, so only a trusted author may have it run; the threat model says who is trusted: docs/design/05-architecture/14-threat-model.md
interface AuthorTrust
{
    // A check that cannot answer is false, never true, so a failed read cannot let a stranger's head run. The head is the one the caller admits, because a branch that moves between the caller's read and the check must not lend one head's proof to another.
    #[NoDiscard('an author nobody looks at may run code on the host')]
    public function isAuthorTrusted(ChangeId $change, CommitId $head): bool;
}
