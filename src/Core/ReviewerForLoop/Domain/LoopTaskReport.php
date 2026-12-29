<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Domain;

use DateTimeImmutable;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The same measures as TaskReport from what the loop leaves behind, because it writes no build row here.
#[Exclude]
final readonly class LoopTaskReport
{
    /**
     * @param list<LoopPullRequest> $pulls
     */
    public function __construct(
        private Week $week,
        private array $pulls,
        public bool $complete,
    ) {
    }

    /**
     * @return list<LoopTaskOutcomes>
     */
    public function tasks(): array
    {
        $pullsOfTasks = $this->pullsOfTasks();
        $tasks = array_map($this->outcomesOf(...), array_keys($pullsOfTasks), $pullsOfTasks);

        return array_values(array_filter($tasks, static fn (LoopTaskOutcomes $task): bool => null !== $task->builds->count || [] !== $task->handOversByCause || $task->cycles instanceof RecordedCount));
    }

    // Over the pull requests and not the listed tasks, because one that closes two issues is one build, and one of a task left off the list can still hold an unknown.
    public function builds(): RecordedCount
    {
        return $this->buildsOf($this->pullsOfTheTasks(), $this->sendBacks());
    }

    public function sendBacks(): RecordedCount
    {
        return $this->sendBacksInTheWeek($this->pullsOfTheTasks());
    }

    /**
     * @return array<string, int>
     */
    public function handOversByCause(): array
    {
        return $this->byCause($this->pullsOfTheTasks());
    }

    // Unknown with pull requests missing from the listing, because one of them may have merged a task first.
    public function mergedTasks(): ?int
    {
        return $this->complete ? count($this->cyclesOfMergedTasks()) : null;
    }

    public function cycles(): RecordedCount
    {
        return $this->complete ? RecordedCount::sumOf(...$this->cyclesOfMergedTasks()) : RecordedCount::notRecorded();
    }

    // Null without a merged task, because an average of none is no zero. Each pull request once, because one that closes two issues was paid for once.
    public function tokensPerTask(): ?RecordedCount
    {
        if (!$this->complete) {
            return RecordedCount::notRecorded();
        }

        $merged = array_filter($this->pullsOfTasks(), fn (array $pulls): bool => $this->mergeInTheWeek($pulls) instanceof DateTimeImmutable);

        if ([] === $merged) {
            return null;
        }

        $pulls = array_filter($this->pullsOfTheTasks(), static fn (LoopPullRequest $pull): bool => [] !== array_intersect($pull->tasks(), array_keys($merged)));

        return RecordedCount::atLeast($this->tokensOf($pulls)->averageOver(count($merged))->count);
    }

    // Only those of the week, because an older one is no news and the number would only grow.
    public function pullRequestsWithoutTask(): int
    {
        return count(array_filter($this->pulls, fn (LoopPullRequest $pull): bool => [] === $pull->tasks() && ($this->week->holds($pull->openedAt()) || $this->isMergedInTheWeek($pull))));
    }

    /**
     * @return array<int, non-empty-list<LoopPullRequest>>
     */
    private function pullsOfTasks(): array
    {
        $pullsOfTasks = [];

        foreach ($this->pullsOfTheTasks() as $pull) {
            foreach ($pull->tasks() as $task) {
                $pullsOfTasks[$task][] = $pull;
            }
        }

        ksort($pullsOfTasks);

        return $pullsOfTasks;
    }

    /**
     * @return list<LoopPullRequest>
     */
    private function pullsOfTheTasks(): array
    {
        return array_values(array_filter($this->pulls, fn (LoopPullRequest $pull): bool => [] !== $pull->tasks() && $this->week->endsAfter($pull->openedAt())));
    }

    /**
     * @param non-empty-list<LoopPullRequest> $pulls
     */
    private function outcomesOf(int $task, array $pulls): LoopTaskOutcomes
    {
        $sendBacks = $this->sendBacksInTheWeek($pulls);
        $builds = $this->buildsOf($pulls, $sendBacks);
        $handOvers = $this->byCause($pulls);
        $merge = $this->mergeInTheWeek($pulls);

        return match (true) {
            !$merge instanceof DateTimeImmutable => new LoopTaskOutcomes($task, $builds, $sendBacks, $handOvers),
            $this->complete => new LoopTaskOutcomes($task, $builds, $sendBacks, $handOvers, $this->cyclesUntil($merge, $pulls), RecordedCount::atLeast($this->tokensOf($pulls)->count)),
            default => new LoopTaskOutcomes($task, $builds, $sendBacks, $handOvers, RecordedCount::notRecorded(), RecordedCount::notRecorded()),
        };
    }

    // Builds are only ever a minimum, because a run of the loop that pushed nothing leaves no trace in the ledger or on the forge.
    /**
     * @param list<LoopPullRequest> $pulls
     */
    private function buildsOf(array $pulls, RecordedCount $sendBacks): RecordedCount
    {
        $opened = count(array_filter($pulls, fn (LoopPullRequest $pull): bool => $this->week->holds($pull->openedAt())));

        return RecordedCount::atLeast($opened + ($sendBacks->count ?? 0));
    }

    // A minimum with pull requests missing from the listing, because an older one can still have been sent back.
    /**
     * @param list<LoopPullRequest> $pulls
     */
    private function sendBacksInTheWeek(array $pulls): RecordedCount
    {
        $sendBacks = $this->sendBacksOf(
            array_filter($pulls, fn (LoopPullRequest $pull): bool => $pull->couldGoBackIn($this->week)),
            $this->week->holds(...),
            $this->week->endsAfter(...),
        );

        return $this->complete ? $sendBacks : $sendBacks->asMinimum();
    }

    /**
     * @param array<int, LoopPullRequest>       $pulls
     * @param callable(DateTimeImmutable): bool $counts
     * @param callable(DateTimeImmutable): bool $isByThen
     */
    private function sendBacksOf(array $pulls, callable $counts, callable $isByThen): RecordedCount
    {
        return RecordedCount::sumOf(...array_values(array_map(static fn (LoopPullRequest $pull): RecordedCount => $pull->sendBacks($counts(...), $isByThen(...)), $pulls)));
    }

    /**
     * @param list<LoopPullRequest> $pulls
     *
     * @return array<string, int>
     */
    private function byCause(array $pulls): array
    {
        $counts = array_count_values(array_merge(...array_map(fn (LoopPullRequest $pull): array => $pull->causesHandedOverIn($this->week), $pulls)));
        ksort($counts);

        return $counts;
    }

    // The first merge only, so a task counts in one week, as LedgerMergedTasks counts it.
    /**
     * @param non-empty-list<LoopPullRequest> $pulls
     */
    private function mergeInTheWeek(array $pulls): ?DateTimeImmutable
    {
        $merges = array_filter(array_map(static fn (LoopPullRequest $pull): ?DateTimeImmutable => $pull->mergedAt(), $pulls));
        $merge = [] === $merges ? null : min($merges);

        return null !== $merge && $this->week->holds($merge) ? $merge : null;
    }

    // The definition of LedgerMergeCycles, because only equal definitions compare: the pull requests opened for the task and their send-backs up to its first merge.
    /**
     * @param non-empty-list<LoopPullRequest> $pulls
     */
    private function cyclesUntil(DateTimeImmutable $merge, array $pulls): RecordedCount
    {
        $opened = array_filter($pulls, static fn (LoopPullRequest $pull): bool => $pull->openedAt() <= $merge);
        $isByTheMerge = static fn (DateTimeImmutable $moment): bool => $moment <= $merge;

        return $this->sendBacksOf($opened, $isByTheMerge, $isByTheMerge)->plus(count($opened));
    }

    // Always a minimum, because what the loop's own builds and reviews used is in no row here.
    /**
     * @param array<int, LoopPullRequest> $pulls
     */
    private function tokensOf(array $pulls): TaskTokens
    {
        return TaskTokens::sumOf(TaskTokens::atLeast(0), ...array_values(array_map(static fn (LoopPullRequest $pull): TaskTokens => $pull->tokens, $pulls)));
    }

    /**
     * @return list<RecordedCount>
     */
    private function cyclesOfMergedTasks(): array
    {
        return array_values(array_filter(array_column($this->tasks(), 'cycles')));
    }

    private function isMergedInTheWeek(LoopPullRequest $pull): bool
    {
        $mergedAt = $pull->mergedAt();

        return $mergedAt instanceof DateTimeImmutable && $this->week->holds($mergedAt);
    }
}
