<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushWaits;
use Intakt\Core\Watcher\Contract\WatcherServices;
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

    public function countWaiting(): int
    {
        return count(array_filter($this->waits->standing(), $this->isWaiting(...)));
    }

    // Not of a project Intakt watches no longer, because nobody would ever end that wait, and not while its task is parked on a question, because the answer to that question comes first.
    private function isWaiting(HeldPush $push): bool
    {
        return array_key_exists($push->project, $this->projects)
            && !array_any($this->questions->tasksOf($push->project), static fn (ParkedTask $parked): bool => $parked->number === $push->issue);
    }
}
