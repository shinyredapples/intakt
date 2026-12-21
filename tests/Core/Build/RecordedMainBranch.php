<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Plugin\Forge\Contract\BranchChange;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Main's commit from the file REWORK_MAIN names, read on every call, so a test moves main by writing the file; no file, or an empty one, is a project on no forge.
final readonly class RecordedMainBranch implements ProjectForgeBranches, ForgeBranches
{
    public function __construct(
        #[Autowire(env: 'REWORK_MAIN')]
        private string $file,
    ) {
    }

    #[Override]
    public function of(string $project): ?ForgeBranches
    {
        return '' === $this->mainCommit() ? null : $this;
    }

    #[Override]
    public function branches(): array
    {
        return [new ForgeBranch('main', new CommitId($this->mainCommit()), true, true, false)];
    }

    #[Override]
    public function changeOf(ForgeBranch $branch): ?BranchChange
    {
        throw new LogicException('The rework holds read main only.');
    }

    #[Override]
    public function hasCommitByAPerson(ForgeBranch $branch, string $intaktIdentity): bool
    {
        throw new LogicException('The rework holds read main only.');
    }

    #[Override]
    public function delete(ForgeBranch $branch): void
    {
        throw new LogicException('The rework holds read main only.');
    }

    #[Override]
    public function restore(BranchRestore $restore): void
    {
        throw new LogicException('The rework holds read main only.');
    }

    private function mainCommit(): string
    {
        return '' !== $this->file && is_file($this->file) ? trim((string) file_get_contents($this->file)) : '';
    }
}
