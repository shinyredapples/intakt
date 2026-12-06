<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

// One enum for the check before a walk and the one inside a claim, because PastTheCap is the same exception to a full review cap in both (docs/design/05-architecture/03-choosing-work.md, step 5): only urgent work may still start, and its claim is marked.
enum CapAdmission: string
{
    case WithinTheCap = 'within_the_cap';
    case PastTheCap = 'past_the_cap';
    case Full = 'full';
}
