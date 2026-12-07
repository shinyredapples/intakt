<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Plugin\WorkSource\Contract\Task;
use Symfony\Component\Uid\Uuid;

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

    // Called inside the claim's transaction, so a claim rolled back leaves no mark.
    public function markWhenPastTheCap(BuildSlots $slots, int $slot, Uuid $start): void
    {
        if (self::UrgentOnly !== $this) {
            return;
        }

        $slots->holdABuildPastTheReviewCap($slot, $start);
    }
}
