<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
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
        private AuthorTrust $authors,
    ) {
    }

    // A lazy proxy, because a head with no earlier round and no start must cost no trust check and no title read; the first use reads them, and every later use of the same object sees that read.
    public function taskAt(OpenChange $open): WatchedTask
    {
        return new ReflectionClass(WatchedTask::class)->newLazyProxy(fn (): WatchedTask => new WatchedTask($this->watchedTask($open)));
    }

    public function startAt(OpenChange $open, WatchedTask $task, Labels $labels = new Labels()): StartReviewAtHead
    {
        return new StartReviewAtHead(new StartReview($this->name, $task->text, new RequestedRound($open->id->value, null, $this->source), $labels), $open->head);
    }

    // Built here alone, because the verdict identity holds the task; only a write-access author's title counts (AGENTS.md), else, or when trust cannot be checked, the instruction alone.
    private function watchedTask(OpenChange $open): string
    {
        if (!$this->authors->isAuthorTrusted($open->id)) {
            return $this->task;
        }

        return $this->publishedTitleOf($open)."\n\n".$this->task;
    }

    // A failed read throws out of the task's first use, so the caller's forge-read back-off holds the head and no round starts with the configured text alone.
    private function publishedTitleOf(OpenChange $open): string
    {
        return $this->texts->publishedOf($this->name, $open->id)->title;
    }
}
