<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Watcher\Contract\WatcherServices;
use Intakt\Plugin\WorkSource\Contract\OwnerQueueTasks;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Which held CI changes are real waits for the push approval, from Intakt's own records as for the merge approval (HeadsBeforeTheOwner). A held change has no pull request, so no CI or review of one can take it out of the count, and whatever these records cannot tell counts.
final readonly class PushesBeforeTheOwner
{
    /**
     * @param array<int|string, mixed> $projects
     */
    public function __construct(
        private HeldPushWaits $waits,
        private ParkedQuestions $questions,
        #[Autowire(param: WatcherServices::PROJECTS)]
        private array $projects,
    ) {
    }

    // Of a task that was closed or failed for good, because no run looks at its push again and it would hold its place for good. Apart from the count, because the read of the task can reach the forge and the count runs under the lock every asker shares.
    /**
     * @throws HeldPushNotRecorded
     */
    public function endThoseOfEndedTasks(OwnerQueueTasks $tasks): void
    {
        foreach (array_filter($this->waits->standing(), fn (HeldPush $push): bool => $this->isOfAnEndedTask($push, $tasks)) as $push) {
            $this->waits->end($push);
        }
    }

    // Can reach the forge, so never under the lock.
    public function isOfAnEndedTask(HeldPush $push, OwnerQueueTasks $tasks): bool
    {
        return $this->isWaiting($push) && $tasks->hasEnded($push->project, $push->issue);
    }

    // The one line that both reserves the place and counts the wait, so no crash between two lines can leave one without the other.
    /**
     * @throws HeldPushNotRecorded
     */
    public function begin(HeldPush $push): void
    {
        $this->waits->begin($push);
    }

    // The place of a revised change is free for whoever goes first, because a newer commit must not pass an older request.
    /**
     * @throws HeldPushNotRecorded
     */
    public function endTheEarlierWaitOf(HeldPush $push): void
    {
        $standing = $this->waits->of($push->project, $push->issue);
        if ($standing instanceof HeldPush && $standing->commit !== $push->commit) {
            $this->waits->end($standing);
        }
    }

    // Without the push of the task given, and out of the same read as the others, because a second read can find one recorded in between and would take another task's place off the count.
    public function countWaiting(?HeldPush $besides = null): int
    {
        return count(array_filter($this->waits->standing(), fn (HeldPush $push): bool => [$besides?->project, $besides?->issue] !== [$push->project, $push->issue] && $this->isWaiting($push)));
    }

    // Not of a project Intakt watches no longer, because nobody would ever end that wait, and not while its task is parked on a question, because the answer to that question comes first. The same for a queued push, which else holds its turn for good.
    public function isWaiting(HeldPush $push): bool
    {
        return array_key_exists($push->project, $this->projects)
            && !array_any($this->questions->tasksOf($push->project), static fn (ParkedTask $parked): bool => $parked->number === $push->issue);
    }
}
