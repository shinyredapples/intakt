<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// Where main stands to one recorded landing, or why it was not pushed to. Unsettled stays apart from every refusal, because nothing yet shows how the push ended: main still holds the recorded commit while the answer is missing, or main could not be read after the push, also after a rejected one (docs/design/05-architecture/08-merge.md, watching main).
enum MainStanding: string
{
    case Landed = 'landed';
    case Unsettled = 'unsettled';
    case Moved = 'moved';
    case BranchMoved = 'branch_moved';
    case PushRefused = 'push_refused';
    case NotFastForward = 'not_fast_forward';
    case Unsigned = 'unsigned';
}
