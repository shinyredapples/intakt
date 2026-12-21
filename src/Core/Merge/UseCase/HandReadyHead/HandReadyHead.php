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
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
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
        $this->inTurnOf($project, function () use ($project, $change, $head): void {
            if ($this->preparedMergeOf($project, $change->value) === $head->hash) {
                return;
            }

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

            return null !== $queued && $queued !== $pushed->hash && $this->preparedMergeOf($project, $change->value) !== $pushed->hash && $this->turns->release(new ChangeHead($project, $change->value, $queued), LandingRelease::NoLongerReady);
        });
    }

    public function isPreparedMerge(string $project, ChangeId $change, CommitId $head): bool
    {
        return $this->inTurnOf($project, fn (): bool => $this->preparedMergeOf($project, $change->value) === $head->hash);
    }

    // Waiting heads first, so the holder's release cannot hand the slot to a closed or replaced head.
    public function releaseClosed(string $project, array $open): array
    {
        $listed = array_column(array_map(static fn (OpenChange $change): array => [$change->id->value, $change->head->hash], $open), 1, 0);

        return $this->inTurnOf($project, function () use ($project, $open, $listed): array {
            $queued = array_map(static fn (ReadyHead $ready): array => [$ready->change, $ready->head], $this->slots->waiting($project));
            $holder = $this->slots->holderOf($project);
            foreach ([...$queued, [$holder?->change, $holder?->head]] as [$change, $head]) {
                if (null !== $change && ($listed[$change] ?? null) !== $head && !self::isTheMergeOf($holder, $change, $listed[$change] ?? null)) {
                    $this->turns->release(new ChangeHead($project, $change, $head), LandingRelease::NoLongerReady);
                }
            }

            return array_values(array_filter($open, static fn (OpenChange $change): bool => self::isTheMergeOf($holder, $change->id->value, $change->head->hash)));
        });
    }

    // Null unless the change holds the slot, because only the holder's turn prepares a merge.
    private function preparedMergeOf(string $project, string $change): ?string
    {
        $holder = $this->slots->holderOf($project);

        return $holder?->change === $change ? $holder->merged : null;
    }

    private static function isTheMergeOf(?LandingSlot $holder, string $change, ?string $listed): bool
    {
        return null !== $listed && $holder?->change === $change && $holder->merged === $listed;
    }

    // A new commit invalidates the holder's approval, so the slot goes to older waiters first.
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
