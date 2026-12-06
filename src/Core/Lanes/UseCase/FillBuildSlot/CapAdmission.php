<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

// PastTheCap is the design's one exception to a full review cap: before a walk it means only urgent work may still start, and for a task about to be claimed it admits that urgent task and asks for its claim to be marked.
enum CapAdmission: string
{
    case WithinTheCap = 'within_the_cap';
    case PastTheCap = 'past_the_cap';
    case Full = 'full';
}
