<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Plugin\WorkSource\Contract\Task;

enum CapAdmission: string
{
    case WithinTheCap = 'within_the_cap';
    case UrgentOnly = 'urgent_only';
    case Full = 'full';

    // Null lets the claim go on. A walk that asked for urgent work only and finds the cap open again hands its projects to a normal walk instead, because normal work may start now; a normal walk whose normal pick finds the cap full, with no build past it yet, hands them to an urgent-only walk, because another project's urgent work may start now.
    public function refusalOf(Task $task, Walk $walk): ?Claim
    {
        return match (true) {
            self::Full === $this => Claim::CapFull,
            self::UrgentOnly === $this && !$task->isUrgent() => $walk->isUrgentOnly() ? Claim::CapFull : Claim::CapClosed,
            self::WithinTheCap === $this && $walk->isUrgentOnly() => Claim::CapOpened,
            default => null,
        };
    }
}
