<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\HandReadyHead;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Messenger\Exception\ExceptionInterface;

// Only landing waits for the slot: reviews and CI of every other head go on while it is held, because nothing outside this module reads it.
#[AsAlias(LandingQueue::class)]
final readonly class HandReadyHead implements LandingQueue
{
    public function __construct(
        private LandingSlots $slots,
        private LandingTurns $turns,
        private ClockInterface $clock,
    ) {
    }

    public function handReadyHead(string $project, ChangeId $change, CommitId $head): void
    {
        $this->inTurnOf($project, function () use ($project, $change, $head): void {
            $this->releaseAnOlderHeadOfTheChange($project, $change->value, $head->hash);
            $this->slots->queue(new ReadyHead($project, $change->value, $head->hash, $this->clock->now()));
            $this->turns->giveToTheOldest($project);
        });
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return $this->inTurnOf($project, fn (): bool => $this->turns->release(new ChangeHead($project, $change->value), $why));
    }

    public function releaseOnPush(string $project, ChangeId $change, CommitId $pushed): bool
    {
        return $this->inTurnOf($project, function () use ($project, $change, $pushed): bool {
            $queued = $this->slots->queuedHeadOf($project, $change->value);

            return null !== $queued && $queued !== $pushed->hash && $this->turns->release(new ChangeHead($project, $change->value, $queued), LandingRelease::NoLongerReady);
        });
    }

    // A newer head of the change that holds the slot means the holder is no longer what was approved, so it gives the slot back before the newer head queues.
    private function releaseAnOlderHeadOfTheChange(string $project, string $change, string $head): void
    {
        $holder = $this->slots->holderOf($project);
        if (!$holder instanceof LandingSlot || $holder->change !== $change || $holder->head === $head) {
            return;
        }

        $this->turns->release(new ChangeHead($project, $change, $holder->head), LandingRelease::NoLongerReady);
    }

    /**
     * @template T
     *
     * @param Closure(): T $work
     *
     * @return T
     */
    private function inTurnOf(string $project, Closure $work): mixed
    {
        try {
            return $this->slots->inTurnOf($project, $work);
        } catch (Exception|LandingNotRecorded|ExceptionInterface $failure) {
            throw LandingNotChanged::of($project, $failure);
        }
    }
}
