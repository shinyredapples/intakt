<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

// Kept with a publication, because only the owner's approval of the head settles a P1 or P2 that only the owner can fix (docs/design/03-goals-and-non-goals.md, #4872), so the label and the board must tell that request for changes from one a rework settles without reading the act list for every card.
enum OwnerFindings: string
{
    case None = 'none';
    case Open = 'open';
}
