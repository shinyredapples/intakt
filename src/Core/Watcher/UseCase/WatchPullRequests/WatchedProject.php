<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\OpenChange;
use ReflectionClass;

final readonly class WatchedProject
{
    public function __construct(
        public string $name,
        public ChangeSource $source,
        public string $task,
        private ChangeTexts $texts,
    ) {
    }

    // A lazy ghost, because a head with no earlier round and no start must cost no title read; the first use reads it, and every later use of the same object sees that read.
    public function taskAt(OpenChange $open): WatchedTask
    {
        return new ReflectionClass(WatchedTask::class)->newLazyGhost(function (WatchedTask $task) use ($open): void {
            $task->__construct($this->watchedTask($this->publishedTitleOf($open)));
        });
    }

    public function startAt(OpenChange $open, WatchedTask $task, Labels $labels = new Labels()): StartReviewAtHead
    {
        return new StartReviewAtHead(new StartReview($this->name, $task->text, new RequestedRound($open->id->value, null, $this->source), $labels), $open->head);
    }

    // A failed read throws out of the task's first use, so the caller's forge-read back-off holds the head and no round starts with the configured text alone.
    private function publishedTitleOf(OpenChange $open): string
    {
        return $this->texts->publishedOf($this->name, $open->id)->title;
    }

    // Built here alone, because the verdict identity holds the task: the same title and instruction must give the same bytes. Review fences the whole task as untrusted text.
    private function watchedTask(string $title): string
    {
        return $title."\n\n".$this->task;
    }
}
