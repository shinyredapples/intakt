<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Git\Contract\ArchivedBranch;
use Intakt\Core\Git\Contract\BranchArchive;
use Intakt\Core\Git\Contract\BranchNotArchived;
use Intakt\Core\Git\Contract\MirroredHead;
use Intakt\Plugin\Forge\Contract\BranchChange;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Plugin\GitHubForge\Contract\CloseOutcome;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskCloses;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;

// What a landing leaves to do on the forge, with every write in order, because the order (archive before delete, main read back before anything) is what keeps a crash harmless.
final class LandedForge implements TaskCloses, TaskComments, BranchArchive, ProjectForgeBranches, ForgeBranches
{
    /** @var list<string> */
    public array $writes = [];

    /** @var array<string, string> */
    public array $comments = [];

    public CloseOutcome $closing = CloseOutcome::Closed;

    public BranchChangeState $branchState = BranchChangeState::Merged;

    public bool $isProtected = false;

    // Run at the start of a write named by its first word, so a test can fail or stop the job there.
    /** @var array<string, Closure(): void> */
    public array $before = [];

    // Run once the forge has made the write named by its first word, because a job killed there has not recorded that step yet.
    /** @var array<string, Closure(): void> */
    public array $after = [];

    /**
     * @param array<string, string> $heads
     */
    public function __construct(
        public array $heads,
        private readonly LandingWorld $world,
    ) {
    }

    public function closeAsCompleted(string $project, int $number, KeyedComment $comment): CloseOutcome
    {
        $this->write('close '.$number);
        $this->comments[$number.' '.$comment->key] = $comment->body;
        $this->world->taskOpen = CloseOutcome::Closed !== $this->closing;
        $this->made('close');

        return $this->closing;
    }

    public function isClosedHere(string $project, int $number): bool
    {
        return !$this->world->taskOpen;
    }

    // Once per key as the forge plugin does, so a comment asked for twice shows once in the comments and twice in the writes.
    public function postOnce(string $project, int $number, KeyedComment $comment): void
    {
        $this->write('comment '.$number);
        $this->comments[$number.' '.$comment->key] = $comment->body;
        $this->made('comment');
    }

    public function archive(MirroredHead $head): ArchivedBranch
    {
        $this->write('archive '.$head->head->branch);

        return new ArchivedBranch('refs/intakt/archive/'.$head->head->branch, $head->head, new DateTimeImmutable('2026-12-19T10:00:00+00:00'));
    }

    public function newestOf(string $project, string $branch): ArchivedBranch
    {
        throw BranchNotArchived::because('a landing restores nothing');
    }

    public function of(string $project): ForgeBranches
    {
        return $this;
    }

    public function branches(): array
    {
        return array_map(fn (string $name, string $head): ForgeBranch => new ForgeBranch(
            $name,
            new CommitId($head),
            isDefault: 'main' === $name,
            isProtected: $this->isProtected,
            isSymbolic: false,
        ), array_keys($this->heads), array_values($this->heads));
    }

    public function changeOf(ForgeBranch $branch): BranchChange
    {
        return new BranchChange($this->branchState);
    }

    public function hasCommitByAPerson(ForgeBranch $branch, string $intaktIdentity): bool
    {
        return false;
    }

    public function delete(ForgeBranch $branch): void
    {
        $this->write('delete '.$branch->name);
        unset($this->heads[$branch->name]);
        $this->made('delete');
    }

    public function restore(BranchRestore $restore): void
    {
        throw new ForgeWriteFailed('A landing restores nothing.');
    }

    private function write(string $write): void
    {
        ($this->before[explode(' ', $write)[0]] ?? null)?->__invoke();
        $this->writes[] = $write;
    }

    private function made(string $write): void
    {
        ($this->after[$write] ?? null)?->__invoke();
    }
}
