<?php

declare(strict_types=1);

namespace Intakt\Core\Git\UseCase\PushBranch;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Core\Git\Contract\RemoteWrite;
use Intakt\Core\Git\Contract\UnsignedCommitRefused;
use Intakt\Core\Git\Domain\Mirrors;
use Intakt\Core\Git\Domain\ProjectNameRefused;
use NoDiscard;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\AsAlias;

// Every check runs on the project's mirror and the push names both commits, so main moves to exactly the recorded head from exactly the recorded commit or not at all.
#[AsAlias(MainAdvance::class)]
final readonly class AdvanceMain implements MainAdvance
{
    private const string BRANCHES = 'refs/heads/';

    // The remote's own "no" to a ref, or git's when its lease check already sees another main and sends nothing; without "[remote failure]", because that only says the remote's report never came.
    private const string REJECTED = '/^!\t[^\t]*\t\[(?:remote )?rejected\]/m';

    // Main was already at the head when git looked, because somebody moved it there after the check; git then exits with 0 although it pushed nothing.
    private const string UP_TO_DATE = '/^=\t/m';

    public function __construct(
        private BranchGit $git,
        private SignedCommits $signed,
        private Mirrors $mirrors,
    ) {
    }

    // Repeated from the interface, because PHP reports a discarded result only for the method that runs.
    #[Override]
    #[NoDiscard('a landing that did not reach main must not be recorded as one')]
    public function advance(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding
    {
        $repository = $this->mirrorOf($landing->project);
        $git = $this->gitFor($landing, $remote, $credential);

        if ($git->remoteTip($repository, $remote, $landing->mainBranch) !== $landing->main) {
            return MainStanding::Moved;
        }

        if ($this->branchMoved($git, $landing, $remote)) {
            return MainStanding::BranchMoved;
        }

        // Both fetched again without writing a ref, because the mirror is a cache that may have been cloned anew since the merge was prepared.
        $git->outputFromRemote($repository, ['fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', $remote, self::BRANCHES.$landing->branch, self::BRANCHES.$landing->mainBranch]);

        // Again after the fetch, because a branch that advanced during it still brings the recorded head along as an ancestor.
        if ($this->branchMoved($git, $landing, $remote)) {
            return MainStanding::BranchMoved;
        }

        return $this->refusalOf($repository, $landing) ?? $this->pushOnce($git, $landing, $remote);
    }

    #[Override]
    #[NoDiscard('the answer is the only trace of a push whose response was lost')]
    public function standingOf(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential = null): MainStanding
    {
        return $this->readBack($this->gitFor($landing, $remote, $credential), $landing, $remote);
    }

    private function mirrorOf(string $project): string
    {
        try {
            return $this->mirrors->pathOf($project);
        } catch (ProjectNameRefused $refused) {
            throw BranchNotPushed::because($refused->getMessage(), $refused);
        }
    }

    private function gitFor(BranchMerge $landing, #[SensitiveParameter] string $remote, ?RemoteCredential $credential): BranchGit
    {
        $repository = $this->mirrorOf($landing->project);
        $git = $this->git->authenticatedBy($credential);
        $git->refuseMalformedBranch($repository, $landing->branch);
        $git->refuseMalformedBranch($repository, $landing->mainBranch);
        $git->refuseRewrittenRemote($repository, $remote);

        return $git;
    }

    // A branch that is gone counts as moved, because its pull request no longer offers the recorded head. Impure, because it is asked again after the fetch.
    /**
     * @phpstan-impure
     */
    private function branchMoved(BranchGit $git, BranchMerge $landing, #[SensitiveParameter] string $remote): bool
    {
        return $git->remoteTip($this->mirrorOf($landing->project), $remote, $landing->branch) !== $landing->head;
    }

    // Every commit new to main carries the orchestrator's signature, because a head with another's commits lands by the forge's merge call and never by this push.
    private function refusalOf(string $repository, BranchMerge $landing): ?MainStanding
    {
        if (!$this->git->descendsFrom($repository, $landing->head, $landing->main)) {
            return MainStanding::NotFastForward;
        }

        try {
            $this->signed->verify($repository, $landing->head, $landing->main);
        } catch (UnsignedCommitRefused) {
            return MainStanding::Unsigned;
        }

        return null;
    }

    // Leased on the recorded commit, so the remote compares and moves main in one step; never a forced update, because the head was just shown to build on that commit.
    private function pushOnce(BranchGit $git, BranchMerge $landing, #[SensitiveParameter] string $remote): MainStanding
    {
        $ref = self::BRANCHES.$landing->mainBranch;

        try {
            [, $statuses] = $git->outcomeAtRemote($this->mirrorOf($landing->project), ['push', '--porcelain', '--no-follow-tags', '--no-signed', '--force-with-lease='.$ref.':'.$landing->main, '--', $remote, $landing->head.':'.$ref]);
        } catch (BranchNotPushed $stopped) {
            $statuses = RemoteWrite::None === $stopped->write ? throw $stopped : '';
        }

        $standing = $this->standingAfterThePush($git, $landing, $remote);

        // An unread main comes first, because whatever git answered, nobody saw where main stands now. Never landed after a rejection or an up-to-date main, because main that holds the head all the same was moved by somebody else.
        return match (true) {
            !$standing instanceof MainStanding => MainStanding::Unsettled,
            1 === preg_match(self::UP_TO_DATE, $statuses) => MainStanding::Moved,
            1 !== preg_match(self::REJECTED, $statuses) => $standing,
            MainStanding::Unsettled === $standing => MainStanding::PushRefused,
            default => MainStanding::Moved,
        };
    }

    // Null when main cannot be read, because the push may have moved it: that is neither a failure of the landing nor a main that stayed.
    private function standingAfterThePush(BranchGit $git, BranchMerge $landing, #[SensitiveParameter] string $remote): ?MainStanding
    {
        try {
            return $this->readBack($git, $landing, $remote);
        } catch (BranchNotPushed) {
            return null;
        }
    }

    // Judged by one read of main, because main can move again at any time, and once it is at neither the recorded commit nor the head the leased push can no longer succeed.
    private function readBack(BranchGit $git, BranchMerge $landing, #[SensitiveParameter] string $remote): MainStanding
    {
        $repository = $this->mirrorOf($landing->project);
        $tip = $git->remoteTip($repository, $remote, $landing->mainBranch);

        if (null === $tip) {
            return MainStanding::Moved;
        }

        if ($tip === $landing->head) {
            return MainStanding::Landed;
        }

        if ($tip === $landing->main) {
            return MainStanding::Unsettled;
        }

        $git->outputFromRemote($repository, ['fetch', '--quiet', '--no-tags', '--no-write-fetch-head', '--', $remote, self::BRANCHES.$landing->mainBranch]);

        return $this->holdsTheHead($repository, $tip, $landing->head) ? MainStanding::Landed : MainStanding::Moved;
    }

    // The tip is looked up first and fails when main was rewritten before the fetch, because only a mirror that has the tip shows by lacking the head that main does not hold it.
    private function holdsTheHead(string $repository, string $tip, string $head): bool
    {
        $this->git->lines($repository, ['rev-list', '--no-walk', $tip]);

        return '' !== $this->git->lines($repository, ['rev-list', '--no-walk', '--ignore-missing', $head])
            && $this->git->descendsFrom($repository, $tip, $head);
    }
}
