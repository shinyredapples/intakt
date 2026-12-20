<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

enum DeployProcessFinding
{
    // Alive in the deploy's group, so the group signal reaches it.
    case Member;

    // Alive outside the group, but in the deploy's session or carrying its marker, so it is signaled on its own.
    case Outsider;

    case Unrelated;

    // Gone or a zombie, so it runs nothing more, but the scan lists again because it may have forked a child the listing missed.
    case Ended;

    // It may be alive and the deploy's, but the read cannot tell.
    case Undetermined;

    public function mayBeTheDeploysAndAlive(): bool
    {
        return in_array($this, [self::Member, self::Outsider, self::Undetermined], true);
    }
}
