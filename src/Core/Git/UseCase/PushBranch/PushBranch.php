<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\PushBranch;

use Closure;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\BranchPush;
use Intakt\Core\Git\Contract\BranchPushRequest;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\PushedBranch;
use Intakt\Core\Git\Contract\RefusedPush;
use Intakt\Core\HandBack\Contract\CheckResults;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeOpening;
use Intakt\Plugin\Forge\Contract\ProposedChange;
use NoDiscard;
use Override;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\LockInterface;
use Throwable;

final readonly class PushBranch implements BranchPush
{
    private const string BRANCHES = 'refs/heads/';

    public function __construct(
        private BranchGit $git,
        private SignedCommits $signed,
        private PushRecords $records,
        private ChangeOpening $changes,
        private LockFactory $locks,
        private CheckResults $checks,
    ) {
    }

    // Repeated from the interface, because PHP reports a discarded result only for the method that runs.
    #[Override]
    #[NoDiscard('a merge-main outcome has to go back to the builder, and a refused push to its caller')]
    public function push(BranchPushRequest $request): PushedBranch|MainConflicts|RefusedPush
    {
        return $this->locked($request, $this->pushed(...));
    }

    // The same lock as the push, so no push of the branch runs between the read of the remote branch and the pull request write.
    #[Override]
    public function openChange(BranchPushRequest $request, PushedBranch $pushed): ChangeId
    {
        return $this->locked($request, fn (BranchPushRequest $request): ChangeId => $this->changeOfPushed($request, $pushed));
    }

    private function pushed(BranchPushRequest $request): PushedBranch|MainConflicts|RefusedPush
    {
        $this->git->refuseRewrittenRemote($request->repository, $request->remote);
        $main = $this->mainOf($request->repository);
        $this->refuseAStaleMain($request, $main);
        $head = $this->signed->of($request->repository, $request->accepted, $main);
        $this->signed->verify($request->repository, $head, $main);
        // Before any remote write, so a claim that fails publishes nothing.
        $request->headClaim?->claim($head);
        $this->checks->carryToSigned($request->accepted->head, $head);

        return $this->lackingRequiredCommit($request, $head) ?? $this->notLanded($request, $head, $main) ?? new PushedBranch($head, $main, $this->records->changeRecordsOf($request));
    }

    /**
     * @template T
     *
     * @param Closure(BranchPushRequest): T $work
     *
     * @return T
     */
    private function locked(BranchPushRequest $request, Closure $work): mixed
    {
        $lock = $this->lockedBranch($request);

        try {
            $outcome = $work($request);
            // Boundary: releases the branch lock on any failure and rethrows it, because a lock left held would refuse the branch's later pushes until it expires.
        } catch (Throwable $failure) {
            $this->releaseAfter($lock);

            throw $failure;
        }

        $this->release($lock);

        return $outcome;
    }

    // A store failure becomes the contract's own failure, because a caller of BranchPush must not know which lock store the Git module uses.
    private function lockedBranch(BranchPushRequest $request): LockInterface
    {
        // Released here only, never on destruct: Symfony's destructor would release a lock whose release failed once more and throw past BranchNotPushed.
        $lock = $this->locks->createLock(PushLockName::of($request->project, $request->branch), autoRelease: false);

        try {
            // Without waiting, because a push that meets another push of the same branch has nothing to add; its caller tries again later.
            $acquired = $lock->acquire(false);
        } catch (ExceptionInterface $failure) {
            throw BranchNotPushed::because('the lock store failed: '.$failure->getMessage(), $failure);
        }

        return $acquired ? $lock : throw BranchNotPushed::because('another push of this branch is running');
    }

    // The head the push returned, never signed again: a main that gained one of the accepted commits since signs to another commit, while the remote still holds the pushed one.
    private function changeOfPushed(BranchPushRequest $request, PushedBranch $pushed): ChangeId
    {
        $this->git->refuseRewrittenRemote($request->repository, $request->remote);
        $head = $pushed->head;

        if (!$this->records->hasPushed($request, $head)) {
            throw BranchNotPushed::because(sprintf('this head of %s is not pushed yet, so no pull request is opened', $request->branch));
        }

        $this->refuseAMovedBranch($request, $head, $this->git->remoteTip($request->repository, $request->remote, $request->branch));

        // Refused when another run wrote the branch's pull request after this push returned, because that run came later and its text is the newer one, also for the same head.
        if ($this->records->changeRecordsOf($request) !== $pushed->changeRecords) {
            throw BranchNotPushed::because(sprintf('a later run wrote the pull request of %s since this head was pushed', $request->branch));
        }

        // Refused instead of opened against either branch, because the push checked nothing against the new one and the project left the old one.
        if ($this->mainOf($request->repository) !== $pushed->main) {
            throw BranchNotPushed::because(sprintf('the main of %s changed since the push', $request->branch));
        }

        $this->refuseAStaleMain($request, $pushed->main);

        return $this->openedChange($request, $pushed);
    }

    // The failure of the push is what its caller needs, and a lock left held expires with its time to live.
    private function releaseAfter(LockInterface $lock): void
    {
        try {
            $this->release($lock);
        } catch (BranchNotPushed) {
            return;
        }
    }

    // Reported as not pushed even after a push, because the next call finds the recorded push at the remote tip and reports the branch pushed without pushing again.
    private function release(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (ExceptionInterface) {
            // Once more, so a store back after a short outage frees the branch now instead of at the lock's expiry.
            $this->releaseOnce($lock);
        }
    }

    private function releaseOnce(LockInterface $lock): void
    {
        try {
            $lock->release();
        } catch (ExceptionInterface $failure) {
            throw BranchNotPushed::because('the lock store failed: '.$failure->getMessage(), $failure);
        }
    }

    private function mainOf(string $repository): string
    {
        $main = $this->git->lines($repository, ['symbolic-ref', '--quiet', 'HEAD']);

        return str_starts_with($main, self::BRANCHES) ? $main : throw BranchNotPushed::because('the repository\'s HEAD names no branch, so it has no main');
    }

    // Refused instead of re-pointing the mirror's HEAD, because only the mirror update fetches the new branch, and the hand-back was checked against the old one: docs/architecture/branch-push.md
    private function refuseAStaleMain(BranchPushRequest $request, string $main): void
    {
        if ($this->git->remoteDefault($request->repository, $request->remote) !== $main) {
            throw BranchNotPushed::because(sprintf('the remote\'s default branch is not the main of the repository (%s), so %s is neither pushed nor opened against it until the mirror is updated', $main, $request->branch));
        }
    }

    // Before any write, so a head that lacks the commit it must carry never reaches the remote; a commit the mirror lacks fails the push, as git cannot tell then.
    private function lackingRequiredCommit(BranchPushRequest $request, string $head): ?RefusedPush
    {
        if (null === $request->mustContain || $this->git->descendsFrom($request->repository, $head, $request->mustContain)) {
            return null;
        }

        return new RefusedPush(sprintf('the new head of %s does not contain commit %s, which this push must carry', $request->branch, $request->mustContain));
    }

    // Null only when the remote branch is the signed head, because the caller writes the pull request for nothing else.
    private function notLanded(BranchPushRequest $request, string $head, string $main): MainConflicts|RefusedPush|null
    {
        // Read on every call, also for a recorded push, because the ledger knows nothing of a later head or of another writer that moved the branch since.
        $remoteTip = $this->git->remoteTip($request->repository, $request->remote, $request->branch);

        if ($this->records->hasPushed($request, $head)) {
            $this->refuseAMovedBranch($request, $head, $remoteTip);

            return null;
        }

        // Not when the remote already holds this signed head: a crash after the push left only its record missing, and a main that conflicts since cannot take the push back. Nor for unfinished work, because a conflict would lose its commits.
        $conflicts = $remoteTip === $head || $request->unfinished ? null : $this->conflictsWith($request, $main);

        if ($conflicts instanceof MainConflicts) {
            return $conflicts;
        }

        // Before push_intended and git push, because a push moves the head of every open pull request of the branch, also of one another account opened.
        $this->changes->refuseForeignChange($this->proposedChange($request, $main));

        $this->intendPush($request, $head, $remoteTip);
        // Last, right before git push, because the forge check and the ledger append are slower than a change of the default branch.
        $this->refuseAStaleMain($request, $main);

        return $this->pushOnce($request, $head, $remoteTip);
    }

    // Refused before the pull request is written, because a late retry of an earlier head must not overwrite the text of the head that replaced it.
    private function refuseAMovedBranch(BranchPushRequest $request, string $head, ?string $remoteTip): void
    {
        if ($remoteTip !== $head) {
            throw BranchNotPushed::because(sprintf('the remote branch %s moved since this head was pushed', $request->branch));
        }
    }

    // The merge is tried in the repository's object store only, so a conflict leaves nothing on the remote and no ref anywhere.
    private function conflictsWith(BranchPushRequest $request, string $main): ?MainConflicts
    {
        $paths = $this->git->mergeTree($request->repository, $main, $request->accepted->head);

        return null === $paths ? null : new MainConflicts(new Paths(...$paths));
    }

    private function openedChange(BranchPushRequest $request, PushedBranch $pushed): ChangeId
    {
        $recorded = $this->records->openedChange($request, $pushed);

        if (null !== $recorded) {
            return new ChangeId($recorded);
        }

        // Recorded before the forge is written to, because a write whose own record is then refused must not leave an earlier text's record as the last word.
        $this->records->intendChange($request, $pushed->head);

        // The forge looks for an open pull request of the branch first, so a crash after the pull request was opened and before it was recorded opens no second one, and a corrected text of the same commits updates the open one.
        $this->refuseAStaleMain($request, $pushed->main);
        $opened = $this->changes->openOrUpdate($this->proposedChange($request, $pushed->main));
        // Not recorded as the pull request of this main when the default branch changed during the write, so a later run asks the forge again.
        $this->refuseAStaleMain($request, $pushed->main);
        $this->records->open($request, $pushed, $opened);

        return $opened->id;
    }

    private function proposedChange(BranchPushRequest $request, string $main): ProposedChange
    {
        return new ProposedChange($request->project, $request->branch, substr($main, strlen(self::BRANCHES)), $request->text);
    }

    private function intendPush(BranchPushRequest $request, string $head, ?string $remoteTip): void
    {
        // Never a forced push: a branch that moved since the checked base is refused here, and the lease of the push refuses one that moves or goes after this read.
        if ($remoteTip !== $head && $remoteTip !== $request->accepted->base) {
            throw BranchNotPushed::because(sprintf('the remote branch %s moved since the hand-back was checked', $request->branch));
        }

        // Checked here, because a push whose lease holds overwrites the branch also when that is no fast-forward.
        if (null !== $remoteTip && $remoteTip !== $head && !$this->git->descendsFrom($request->repository, $head, $remoteTip)) {
            throw BranchNotPushed::because(sprintf('the new head of %s does not build on the remote branch, so pushing it would drop the branch\'s commits', $request->branch));
        }

        if (!$this->records->isIntended($request, $head)) {
            $this->records->intend($request, $head);
        }
    }

    private function pushOnce(BranchPushRequest $request, string $head, ?string $remoteTip): ?RefusedPush
    {
        $alreadyThere = $remoteTip === $head;

        $ref = self::BRANCHES.$request->branch;
        // Leased on the tip read (empty when absent), because a plain push would recreate a branch deleted after the read.
        $exitCode = $alreadyThere ? 0 : $this->git->exitCodeAtRemote($request->repository, ['push', '--quiet', '--force-with-lease='.$ref.':'.($remoteTip ?? ''), '--', $request->remote, $head.':'.$ref]);

        if (0 !== $exitCode) {
            return $this->refused($request, $head, $exitCode);
        }

        $this->records->push($request, $head);

        return null;
    }

    // Recorded, because the caller of a later part reports the refusal from the ledger; the next call reads the remote branch first and tries the push again.
    private function refused(BranchPushRequest $request, string $head, int $exitCode): RefusedPush
    {
        $refused = new RefusedPush(sprintf('the remote refused the push of %s (git push exited with %d)', $request->branch, $exitCode));
        $this->records->refuse($request, $head, $refused->reason);

        return $refused;
    }
}
