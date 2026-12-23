<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\UseCase\ReleaseStrandedClaims;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Intakt\Core\Platform\Contract\QueuedMessages;
use ReflectionProperty;

// A claim whose build or release is still in the queue is not stranded, because a killed worker's row comes back and builds the task, and a queued release frees the slot.
final readonly class ClaimMessagesInQueue
{
    public function __construct(
        private QueuedMessages $messages,
    ) {
    }

    // Both kinds in one read, because a build queues its release before its own message is settled, so between two reads the claim could look as if it had neither.
    public function holdOneOf(SlotClaim $claim): bool
    {
        return $this->messages->holdOneMentioning((string) $claim->task, fn (object $message): bool => match (true) {
            $message instanceof BuildClaimedTask => $this->builds($message, $claim),
            $message instanceof ReleaseBuildSlot => $this->releases($message, $claim),
            default => false,
        });
    }

    // Asked for the claim time first, because a body stored by a release whose class had another shape decodes without it, and reading it would throw.
    private function builds(BuildClaimedTask $build, SlotClaim $claim): bool
    {
        return new ReflectionProperty($build, 'claimedAt')->isInitialized($build)
            && $this->sameMoment($build->claimedAt, $claim)
            && [$build->project, $build->issue, $build->slot] === [$claim->project, $claim->task, $claim->slot];
    }

    // A release without a claim time counts too, because it frees whatever claim of the task holds the slot.
    private function releases(ReleaseBuildSlot $release, SlotClaim $claim): bool
    {
        $claimedAt = $release->claimedAt ?? null;

        return (!$claimedAt instanceof DateTimeImmutable || $this->sameMoment($claimedAt, $claim))
            && [$release->project, $release->task, $release->slot] === [$claim->project, $claim->task, $claim->slot];
    }

    private function sameMoment(DateTimeImmutable $claimedAt, SlotClaim $claim): bool
    {
        return $claimedAt->format('Uu') === $claim->claimedAt->format('Uu');
    }
}
