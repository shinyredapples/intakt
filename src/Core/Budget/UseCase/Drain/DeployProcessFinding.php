<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

// What one read of a listed process showed the cleanup.
enum DeployProcessFinding: string
{
    // Alive in the deploy's group, so the group signal reaches it.
    case Member = 'member';

    // Alive outside the group, but in the deploy's session or carrying its marker, so it is signaled on its own.
    case Outsider = 'outsider';

    case Unrelated = 'unrelated';

    // Gone or a zombie: it runs nothing more, but may have forked a child the listing missed.
    case Ended = 'ended';

    // It may be alive and the deploy's, but the read cannot tell.
    case Undetermined = 'undetermined';
}
