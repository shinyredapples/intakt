<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

enum CapAdmission: string
{
    case WithinTheCap = 'within_the_cap';
    case UrgentOnly = 'urgent_only';
    case Full = 'full';
}
