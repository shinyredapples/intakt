<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Core\Git\Contract\BranchMerge;
use Intakt\Core\Git\Contract\BranchNotPushed;
use Intakt\Core\Git\Contract\MainAdvance;
use Intakt\Core\Git\Contract\MainConflicts;
use Intakt\Core\Git\Contract\MainMerge;
use Intakt\Core\Git\Contract\MainStanding;
use Intakt\Core\Git\Contract\PreparedMerge;
use Intakt\Core\Git\Contract\RemoteCredential;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\LandingBranches;
use NoDiscard;
use Override;

// A git push with the App's token as a header, never a ref made through the REST API, because the merged commit exists only in the project's mirror until it is pushed.
final readonly class GitHubLandingBranches implements LandingBranches
{
    public function __construct(
        private WatchedRepositories $repositories,
        private GitHubBranchCalls $calls,
        private MainMerge $merges,
        private MainAdvance $main,
    ) {
    }

    #[Override]
    #[NoDiscard('a conflict pushes nothing and has to reach the landing')]
    public function prepareMerge(BranchMerge $merge): PreparedMerge|MainConflicts
    {
        try {
            return $this->merges->prepare($merge, $this->repositories->addressOf($merge->project)->pushRemote(), $this->credential());
        } catch (BranchNotPushed|ForgeReadFailed $failed) {
            throw new ForgeWriteFailed(sprintf('Main was not merged into the branch "%s": %s', $merge->branch, $failed->getMessage()), $failed->getCode(), $failed);
        }
    }

    #[Override]
    public function publishMerge(PreparedMerge $merge): void
    {
        try {
            $this->merges->publish($merge, $this->repositories->addressOf($merge->project)->pushRemote(), $this->credential());
        } catch (BranchNotPushed|ForgeReadFailed $failed) {
            throw new ForgeWriteFailed(sprintf('The merge of main was not pushed to the branch "%s": %s', $merge->branch, $failed->getMessage()), $failed->getCode(), $failed);
        }
    }

    #[Override]
    #[NoDiscard('a landing that did not reach main must not be recorded as one')]
    public function moveMain(BranchMerge $landing): MainStanding
    {
        try {
            return $this->main->advance($landing, $this->repositories->addressOf($landing->project)->pushRemote(), $this->credential());
        } catch (BranchNotPushed|ForgeReadFailed $failed) {
            throw new ForgeWriteFailed(sprintf('Main was not moved to the head of "%s": %s', $landing->branch, $failed->getMessage()), $failed->getCode(), $failed);
        }
    }

    #[Override]
    #[NoDiscard('the answer is the only trace of a push whose response was lost')]
    public function standingOnMain(BranchMerge $landing): MainStanding
    {
        try {
            return $this->main->standingOf($landing, $this->repositories->addressOf($landing->project)->pushRemote(), $this->credential());
        } catch (BranchNotPushed|ForgeReadFailed $failed) {
            throw new ForgeWriteFailed(sprintf('Whether main holds the head of "%s" could not be read: %s', $landing->branch, $failed->getMessage()), $failed->getCode(), $failed);
        }
    }

    private function credential(): RemoteCredential
    {
        return new RemoteCredential('x-access-token', $this->calls->pushToken());
    }
}
