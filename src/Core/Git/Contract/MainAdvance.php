<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

use NoDiscard;
use SensitiveParameter;

// The landing's head is the commit main moves to and its main the commit main must still hold, because a fast-forward check alone would let a head land on a main that moved to one of its ancestors (docs/design/05-architecture/08-merge.md, step 3).
interface MainAdvance
{
    // Asks for the push at most once. A failure is thrown only before the push ran, because after it only main itself tells what happened.
    /**
     * @throws BranchNotPushed
     */
    #[NoDiscard('a landing that did not reach main must not be recorded as one')]
    public function advance(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding;

    // Pushes nothing, because it settles a landing whose push may already have arrived: main that holds the head, also below later commits, has landed it.
    /**
     * @throws BranchNotPushed
     */
    #[NoDiscard('the answer is the only trace of a push whose response was lost')]
    public function standingOf(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding;
}
