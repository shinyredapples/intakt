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

final readonly class WatchedProject
{
    public function __construct(
        public string $name,
        public ChangeSource $source,
        // The configured instruction, given after the pull request's own words.
        public string $task,
        private ChangeTexts $texts,
    ) {
    }

    public function startAt(OpenChange $open, Labels $labels = new Labels()): StartReviewAtHead
    {
        return new StartReviewAtHead(new StartReview($this->name, $this->taskOf($open), new RequestedRound($open->id->value, null, $this->source), $labels), $open->head);
    }

    // Built here alone, because the round start and the stale check both ask through this method, and the verdict identity holds the task: the same title and instruction must give the same bytes. Review fences the whole task as untrusted text.
    private function taskOf(OpenChange $open): string
    {
        return $this->texts->publishedOf($this->name, $open->id)->title."\n\n".$this->task;
    }
}
