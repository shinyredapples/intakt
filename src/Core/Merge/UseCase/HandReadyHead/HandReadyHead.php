<?php

declare(strict_types=1);

namespace Intakt\Core\Merge\UseCase\HandReadyHead;

use Closure;
use Doctrine\DBAL\Exception;
use Intakt\Core\Merge\Contract\LandingNotChanged;
use Intakt\Core\Merge\Contract\LandingQueue;
use Intakt\Core\Merge\Contract\LandingRelease;
use Intakt\Core\Merge\Contract\PushedCommit;
use Intakt\Core\Merge\Domain\ChangeHead;
use Intakt\Core\Merge\Domain\LandingSlot;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingNotRecorded;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\Exception\ExceptionInterface as LockFailure;
use Symfony\Component\Messenger\Exception\ExceptionInterface;

// Only landing waits, so other heads run CI and reviews while one lands.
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
        $this->queue(new ReadyHead($project, $change->value, $head->hash, $this->clock->now()));
    }

    public function handListedHead(string $project, OpenChange $listed, string $sentByRound): void
    {
        $this->queue(new ReadyHead($project, $listed->id->value, $listed->head->hash, $listed->updatedAt, $sentByRound));
    }

    public function release(string $project, ChangeId $change, LandingRelease $why): bool
    {
        return $this->inTurnOf($project, fn (): bool => $this->turns->release(new ChangeHead($project, $change->value), $why));
    }

    public function receivePush(PushedCommit $pushed, Closure $review): bool
    {
        [$project, $change, $head] = [$pushed->project, $pushed->change->value, $pushed->head->hash];

        return $this->inTurnOf($project, function () use ($project, $change, $head, $review): bool {
            if ($this->isPreparedMerge($project, $change, $head)) {
                return false;
            }

            $review();
            $queued = $this->slots->queuedHeadOf($project, $change);

            return null !== $queued && $queued !== $head && $this->turns->release(new ChangeHead($project, $change, $queued), LandingRelease::NoLongerReady);
        });
    }

    // Waiting heads first, so the holder's release cannot hand the slot to a closed or replaced head.
    public function releaseClosed(string $project, array $open): array
    {
        $listed = array_column(array_map(static fn (OpenChange $change): array => [$change->id->value, $change->head->hash], $open), 1, 0);

        return $this->inTurnOf($project, function () use ($project, $open, $listed): array {
            $queued = array_map(static fn (ReadyHead $ready): array => [$ready->change, $ready->head], $this->slots->waiting($project));
            $holder = $this->slots->holderOf($project);
            foreach ([...$queued, [$holder?->change, $holder?->head]] as [$change, $head]) {
                if (null !== $change && ($listed[$change] ?? null) !== $head && true !== $holder?->isPreparedMerge($change, $listed[$change] ?? null)) {
                    $this->turns->release(new ChangeHead($project, $change, $head), LandingRelease::NoLongerReady);
                }
            }

            return array_values(array_filter($open, static fn (OpenChange $change): bool => true === $holder?->isPreparedMerge($change->id->value, $change->head->hash)));
        });
    }

    private function queue(ReadyHead $ready): void
    {
        $this->inTurnOf($ready->project, function () use ($ready): void {
            if ($this->isPreparedMerge($ready->project, $ready->change, $ready->head)) {
                return;
            }

            $this->releaseAnOlderHeadOfTheChange($ready->project, $ready->change, $ready->head);
            $this->slots->queue($ready);
            $this->turns->giveToTheNext($ready->project);
        });
    }

    // False unless the change holds the slot, because only the holder's turn prepares a merge.
    private function isPreparedMerge(string $project, string $change, string $commit): bool
    {
        return true === $this->slots->holderOf($project)?->isPreparedMerge($change, $commit);
    }

    // A new commit invalidates the holder's approval, so the slot goes to the heads already waiting first.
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
        } catch (Exception|LandingNotRecorded|ExceptionInterface|LockFailure $failure) {
            throw LandingNotChanged::of($project, $failure);
        }
    }
}
