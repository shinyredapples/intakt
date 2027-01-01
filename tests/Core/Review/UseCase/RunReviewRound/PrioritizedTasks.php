<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;
use Intakt\Plugin\WorkSource\Contract\NothingPicked;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\OwnerQueueTasks;
use Intakt\Plugin\WorkSource\Contract\PassedOverTasks;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkerState;
use Intakt\Plugin\WorkSource\Contract\WorkPick;
use Intakt\Plugin\WorkSource\Contract\WorkQueue;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use LogicException;
use Override;

// A task only behind the pull requests a test names by number, because most heads of these tests need no priority.
final class PrioritizedTasks implements IssueOfChange, WorkSource, OwnerQueueTasks
{
    public int $queueReads = 0;

    // With the project before the number, because two projects have tasks of the same number.
    /** @var list<string> */
    public array $ended = [];

    // Run once, in the middle of the next read of a priority, because that read can reach the forge and another worker can decide meanwhile.
    /** @var (Closure(): void)|null */
    public ?Closure $duringTheNextRead = null;

    /**
     * @param array<int, TaskPriority> $priorities
     */
    public function __construct(public array $priorities = [])
    {
    }

    #[Override]
    public function issueOf(string $project, ChangeId $change): ?int
    {
        $number = (int) ChangeAddress::pullRequestNumber($change->value);

        return array_key_exists($number, $this->priorities) ? $number : null;
    }

    #[Override]
    public function forOwnerQueue(): OwnerQueueTasks
    {
        ++$this->queueReads;

        return $this;
    }

    #[Override]
    public function priorityOf(string $project, int $number): ?TaskPriority
    {
        $other = $this->duringTheNextRead;
        $this->duringTheNextRead = null;
        if ($other instanceof Closure) {
            $other();
        }

        return $this->priorities[$number] ?? null;
    }

    #[Override]
    public function hasEnded(string $project, int $number): bool
    {
        return in_array($project.' '.$number, $this->ended, true);
    }

    #[Override]
    public function nextWork(string $project, WorkerState $worker, PassedOverTasks $passedOver = new PassedOverTasks()): WorkPick
    {
        return WorkPick::nothing(NothingPicked::NoTaskReady);
    }

    #[Override]
    public function queue(string $project): WorkQueue
    {
        return WorkQueue::incomplete();
    }

    #[Override]
    public function openWork(string $project): ?OpenWork
    {
        return null;
    }

    #[Override]
    public function openPullRequestCount(string $project): ?int
    {
        return null;
    }

    #[Override]
    public function stillLists(string $project, int $number): ?false
    {
        return null;
    }

    #[Override]
    public function failedForGood(string $project, int $number, string $reason): void
    {
    }

    #[Override]
    public function fileFollowUp(string $project, FollowUpTask $task): int
    {
        throw new LogicException('The owner\'s queue files no task.');
    }
}
