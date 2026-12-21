<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Core\Git\Contract\RemoteWrite;
use Intakt\Core\Git\Domain\CommitObject;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use NoDiscard;
use Override;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;

// The merge is written to the mirror's object store only, never to a ref there, so a conflict or a refused push leaves nothing behind but unreachable objects.
#[AsAlias(MainMerge::class)]
final readonly class MergeMainIntoBranch implements MainMerge
{
    private const string BRANCHES = 'refs/heads/';

    private const string IDENTITY = 'Intakt <intakt@localhost>';

    public function __construct(
        private BranchGit $git,
        private SignedCommits $signed,
        private LockFactory $locks,
        private Mirrors $mirrors,
        private ClockInterface $clock,
    ) {
    }

    // Repeated from the interface, because PHP reports a discarded result only for the method that runs.
    #[Override]
    #[NoDiscard('a conflict pushes nothing and has to reach the landing')]
    public function prepare(BranchMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): PreparedMerge|MainConflicts
    {
        $repository = $this->mirrorOf($merge->project);
        $git = $this->git->authenticatedBy($credential);
        $this->refuseMalformedBranch($repository, $merge->branch);
        $this->refuseMalformedBranch($repository, $merge->mainBranch);
        $git->refuseRewrittenRemote($repository, $remote);
        $this->fetchTheReadCommits($git, $remote, $merge);

        if ($git->descendsFrom($repository, $merge->head, $merge->main)) {
            return new PreparedMerge($merge->project, $merge->branch, $merge->head, $merge->head);
        }

        $tree = $git->mergedTree($repository, $merge->head, $merge->main);

        return is_string($tree)
            ? new PreparedMerge($merge->project, $merge->branch, $merge->head, $this->mergeCommit($repository, $merge, $tree))
            : new MainConflicts(new Paths(...$tree));
    }

    // A push leased on the approved head, so a branch that moved since, even forward, is refused rather than overwritten (test_fixpass_git.py).
    #[Override]
    public function publish(PreparedMerge $merge, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): void
    {
        $repository = $this->mirrorOf($merge->project);
        $git = $this->git->authenticatedBy($credential);
        $this->refuseMalformedBranch($repository, $merge->branch);
        $lock = $this->lockedBranch($merge);

        try {
            $this->pushOnce($git, $remote, $merge);
        } finally {
            $this->release($lock);
        }
    }

    private function mirrorOf(string $project): string
    {
        try {
            return $this->mirrors->pathOf($project);
        } catch (ProjectNameRefused $refused) {
            throw BranchNotPushed::because($refused->getMessage(), $refused);
        }
    }

    // Before any git call that names the branch, because PHP refuses to start a process with a NUL byte and a name git refuses as a branch could pass for an option or another ref.
    private function refuseMalformedBranch(string $repository, string $branch): void
    {
        if (str_contains($branch, "\0") || !mb_check_encoding($branch, 'UTF-8')) {
            throw BranchNotPushed::because('the branch name is not one git gives a branch');
        }

        $this->git->lines($repository, ['check-ref-format', self::BRANCHES.$branch]);
    }

    // The fetch writes no ref, so the mirror's own update is never disturbed.
    private function fetchTheReadCommits(BranchGit $git, #[SensitiveParameter] string $remote, BranchMerge $merge): void
    {
        $repository = $this->mirrorOf($merge->project);
        $this->refuseMovedTips($git, $remote, $merge);
        $git->outputFromRemote($repository, ['fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', $remote, self::BRANCHES.$merge->branch, self::BRANCHES.$merge->mainBranch]);
        // Again after the fetch, because a branch or main that moved forward during it still brings the read commit along, so the commit being in the mirror does not show that the tip stayed.
        $this->refuseMovedTips($git, $remote, $merge);

        foreach ([$merge->head, $merge->main] as $commit) {
            if ($commit !== $git->lines($repository, ['rev-parse', '--verify', '--end-of-options', $commit.'^{commit}'])) {
                throw BranchNotPushed::because(sprintf('the mirror holds no commit %s after the fetch', $commit));
            }
        }
    }

    // Compared with the forge's answer, because a branch or main that moved since the re-read must not be merged.
    private function refuseMovedTips(BranchGit $git, #[SensitiveParameter] string $remote, BranchMerge $merge): void
    {
        $repository = $this->mirrorOf($merge->project);
        if ($git->remoteTip($repository, $remote, $merge->branch) !== $merge->head) {
            throw BranchNotPushed::because(sprintf('the remote branch %s is not at the head the landing read', $merge->branch));
        }

        if ($git->remoteTip($repository, $remote, $merge->mainBranch) !== $merge->main) {
            throw BranchNotPushed::because(sprintf('the remote main %s is not at the commit the landing read', $merge->mainBranch));
        }
    }

    // The approved head is the first parent, so the branch's own history stays the first-parent line and the push is a fast-forward.
    private function mergeCommit(string $repository, BranchMerge $merge, string $tree): string
    {
        $signature = sprintf('%s %d +0000', self::IDENTITY, $this->clock->now()->getTimestamp());
        $text = sprintf("tree %s\nparent %s\nparent %s\nauthor %s\ncommitter %s\n\nMerge %s into %s\n", $tree, $merge->head, $merge->main, $signature, $signature, $merge->mainBranch, $merge->branch);

        return $this->signed->written($repository, CommitObject::of($text));
    }

    // Without waiting, because a push that meets another push of the same branch has nothing to add; the landing refuses the head and the next hand-off tries again.
    private function lockedBranch(PreparedMerge $merge): LockInterface
    {
        $lock = $this->locks->createLock(PushLockName::of($merge->project, $merge->branch), autoRelease: false);

        try {
            $acquired = $lock->acquire(false);
        } catch (ExceptionInterface $failure) {
            throw BranchNotPushed::because('the lock store failed: '.$failure->getMessage(), $failure);
        }

        return $acquired ? $lock : throw BranchNotPushed::because('another push of this branch is running');
    }

    // A remote already at the merged commit is the push of an earlier try whose answer was lost, so it is not pushed again.
    private function pushOnce(BranchGit $git, #[SensitiveParameter] string $remote, PreparedMerge $merge): void
    {
        $repository = $this->mirrorOf($merge->project);
        $git->refuseRewrittenRemote($repository, $remote);
        $tip = $git->remoteTip($repository, $remote, $merge->branch);
        if ($tip === $merge->merged) {
            return;
        }

        if ($tip !== $merge->head) {
            throw BranchNotPushed::because(sprintf('the remote branch %s moved since the merge was prepared', $merge->branch));
        }

        if (!$git->descendsFrom($repository, $merge->merged, $merge->head)) {
            throw BranchNotPushed::because(sprintf('the merged commit does not build on the head of %s, so pushing it would drop the branch\'s commits', $merge->branch));
        }

        $ref = self::BRANCHES.$merge->branch;
        [$exitCode] = $git->outcomeAtRemote($repository, ['push', '--porcelain', '--no-follow-tags', '--no-signed', '--force-with-lease='.$ref.':'.$merge->head, '--', $remote, $merge->merged.':'.$ref]);
        if (0 !== $exitCode) {
            throw BranchNotPushed::because(sprintf('the remote refused the merge of main into %s (git push exited with %d)', $merge->branch, $exitCode), write: RemoteWrite::Unknown);
        }

        // A read that fails after git push succeeded cannot show the branch untouched, so the write stays uncertain.
        try {
            $pushed = $git->remoteTip($repository, $remote, $merge->branch);
        } catch (BranchNotPushed $failed) {
            throw $failed->after(RemoteWrite::Unknown);
        }

        if ($pushed !== $merge->merged) {
            throw BranchNotPushed::because(sprintf('the remote branch %s is not at the merged commit after the push', $merge->branch), write: RemoteWrite::Unknown);
        }
    }

    // A release that fails is left to the lock's time to live, because the push's own outcome is what the landing needs.
    private function release(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (ExceptionInterface) {
            return;
        }
    }
}
