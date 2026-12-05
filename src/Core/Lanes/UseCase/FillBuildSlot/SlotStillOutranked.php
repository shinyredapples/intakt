<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\FillBuildSlot;

use Symfony\Component\Messenger\Exception\RecoverableMessageHandlingException;

// Recoverable, because the projects still have eligible work: a fill that ran out of walks while other slots kept starting would otherwise be acknowledged with the slot free and nothing queued to fill it again. The delay is the retry strategy's.
final class SlotStillOutranked extends RecoverableMessageHandlingException
{
    public static function of(int $slot, int $walks): self
    {
        return new self(sprintf('Build slot %d was outranked by a newer start in each of its %d walks of the share order.', $slot, $walks));
    }
}
