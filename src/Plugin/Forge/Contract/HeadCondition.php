<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Whether a publication needs the change to still stand at its head when it is posted: an ordinary verdict keeps its own head's status after a push, but a hand-over answers for the head the change has now, and a later one is not the head that ran out of cycles.
enum HeadCondition: string
{
    case Any = 'any';
    case MustBeCurrent = 'must_be_current';
}
