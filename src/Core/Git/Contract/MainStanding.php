<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Contract;

// Where main stands to one recorded landing, or why it was not pushed to. Unsettled stays apart from every refusal, because main still holds the recorded commit while the answer to a push is missing, so that push may yet arrive (docs/design/05-architecture/08-merge.md, watching main).
enum MainStanding: string
{
    case Landed = 'landed';
    case Unsettled = 'unsettled';
    case Moved = 'moved';
    case BranchMoved = 'branch_moved';
    case PushRefused = 'push_refused';
    case NotFastForward = 'not_fast_forward';
    case Unsigned = 'unsigned';
    // Never answered by a push or a read, because one that could not run throws; a landing records it so that a later move of main by somebody else is not taken for its own.
    case NotPushed = 'not_pushed';
}
