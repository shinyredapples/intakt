<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ChangeSource;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\StartReview;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Core\Watcher\Domain\WatchedTaskText;
use Intakt\Plugin\Forge\Contract\AuthorTrust;
use Intakt\Plugin\Forge\Contract\ChangeText;
use Intakt\Plugin\Forge\Contract\ChangeTexts;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use ReflectionClass;
use Throwable;

final readonly class WatchedProject
{
    public function __construct(
        public string $name,
        public ChangeSource $source,
        public string $task,
        private ChangeTexts $texts,
        private AuthorTrust $authors,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    // A lazy proxy, because a head with no earlier round and no start must cost no trust check and no text read; the first use reads them, and every later use of the same object sees that read.
    public function taskAt(OpenChange $open): WatchedTask
    {
        return new ReflectionClass(WatchedTask::class)->newLazyProxy(fn (): WatchedTask => $this->watchedTask($open));
    }

    // Built here alone, because the verdict identity holds the task, so the text a round started with and the one it is compared with must be composed alike.
    public function taskOf(ChangeText $published): WatchedTask
    {
        return new WatchedTask(new WatchedTaskText($this->task)->of($published->title, $published->body), $published);
    }

    public function startAt(OpenChange $open, WatchedTask $task, Labels $labels = new Labels()): StartReviewAtHead
    {
        $round = new RequestedRound($open->id->value, null, $this->source, publishedTextLeftOut: $task->publishedTextLeftOut);

        return new StartReviewAtHead(new StartReview($this->name, $task->text, $round, $labels), $open->head);
    }

    // Only a trusted author's title and description count, else, or when trust cannot be checked, the instruction alone, because the text steers a reviewer: docs/design/05-architecture/14-threat-model.md
    private function watchedTask(OpenChange $open): WatchedTask
    {
        return $this->authorTrusted($open) ? $this->taskOf($this->publishedTextOf($open)) : new WatchedTask($this->task, publishedTextLeftOut: RequestedRound::UNCONFIRMED_TRUST);
    }

    private function authorTrusted(OpenChange $open): bool
    {
        try {
            return $this->authors->isAuthorTrusted($open->id, $open->head);
            // Boundary: logs a trust check that throws and counts the author as untrusted, because a check that cannot answer must neither let the pull request text in nor stop the round.
        } catch (Throwable $unanswered) {
            $this->logger->warning('The pull request title and description stay out of the task, because the trust check failed.', ['change' => $open->id->value, 'exception' => $unanswered]);

            return false;
        }
    }

    // One read for both fields, so the title and the description come from the same edit; a failed read throws out of the task's first use, so the caller's forge-read back-off holds the head and no round starts with the configured text alone.
    private function publishedTextOf(OpenChange $open): ChangeText
    {
        return $this->texts->publishedOf($this->name, $open->id);
    }
}
