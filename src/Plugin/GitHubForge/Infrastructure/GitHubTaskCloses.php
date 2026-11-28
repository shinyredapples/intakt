<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use JsonException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\LockFactory;

#[AsAlias(TaskCloses::class)]
final readonly class GitHubTaskCloses implements TaskCloses
{
    public function __construct(
        private GitHubTaskComments $comments,
        private PartIssueCalls $calls,
        private WatchedRepositories $repositories,
        private LockFactory $locks,
    ) {
    }

    // Held across the comment and the close and not waited for, because two overlapping runs would both read the comments before either posts and both post; the busy one skips the issue and the next tick finds it closed.
    #[Override]
    public function closeAsCompleted(string $project, int $number, KeyedComment $comment): CloseOutcome
    {
        $lock = $this->locks->createLock('task-close-'.hash('sha256', strlen($project).':'.$project.':'.$number));
        if (!$lock->acquire()) {
            return CloseOutcome::Busy;
        }

        try {
            if ($this->wasReopenedAfter($project, $number, $comment)) {
                return CloseOutcome::Reopened;
            }

            $this->closedWithComment($project, $number, $comment);
        } finally {
            $lock->release();
        }

        return CloseOutcome::Closed;
    }

    // False for an answer about another issue or another repository, because GitHub follows a transferred issue to where it lives now, and a part moved away is not closed here.
    #[Override]
    public function isClosedHere(string $project, int $number): bool
    {
        $path = $this->repositories->addressOf($project)->path();
        $issue = $this->issueAt($path, $number);
        $repository = $issue['repository_url'] ?? null;

        return $number === ($issue['number'] ?? null) && is_string($repository) && str_ends_with(strtolower($repository), strtolower($path)) && 'closed' === $issue['state'];
    }

    // Both the comment and GitHub's reason, because the comment alone also stays after a close GitHub refused, which the next tick must retry; an open issue whose reason is "reopened" was closed and opened again by a person.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function wasReopenedAfter(string $project, int $number, KeyedComment $comment): bool
    {
        $issue = $this->issueAt($this->repositories->addressOf($project)->path(), $number);

        return 'open' === $issue['state'] && 'reopened' === ($issue['state_reason'] ?? null) && $this->comments->holds($project, $number, $comment->key);
    }

    /**
     * @return array{state: string}&array<mixed>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function issueAt(string $path, int $number): array
    {
        $answer = $this->calls->read($path.'/issues/'.$number, [])->body;

        try {
            $issue = json_decode($answer, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub answered the read of an issue with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        $state = is_array($issue) ? ($issue['state'] ?? null) : null;
        if (!is_array($issue) || !str_starts_with(ltrim($answer), '{') || !is_string($state) || array_key_exists('pull_request', $issue)) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of #%d with something other than an issue.', $number));
        }

        return ['state' => $state, ...$issue];
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function closedWithComment(string $project, int $number, KeyedComment $comment): void
    {
        $this->comments->postOnce($project, $number, $comment);

        $closed = $this->calls->written('PATCH', $this->repositories->addressOf($project)->path().'/issues/'.$number, ['state' => 'closed', 'state_reason' => 'completed']);

        // Checked, because an answer that is not the closed issue says nothing about whether GitHub closed it, and the next listing would show it open anyway.
        if ($number !== ($closed['number'] ?? null) || 'closed' !== ($closed['state'] ?? null)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered the close of #%d without that issue closed.', $number));
        }
    }
}
