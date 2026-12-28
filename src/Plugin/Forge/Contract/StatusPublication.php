<?php

declare(strict_types=1);

namespace Intakt\Plugin\Forge\Contract;

// Whether a forge posts a verdict's status again when the head already shows it, because only a retry-safe publication (the review cycle hand-over) checks the head first, and every other verdict keeps posting its status on each delivery. Such a publication's comment counts as posted only with the same text under its marker (issue #5293), because the hand-over keeps its marker when a later claim of the head changes its limit.
enum StatusPublication: string
{
    case Always = 'always';
    case UnlessPublished = 'unless_published';
    // No status at all, because a comment that judges no head must not change one.
    case Never = 'never';
}
