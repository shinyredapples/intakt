<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Override;

final readonly class GitHubBlockerMarks implements BlockerMarks
{
    // A label, because GitHub adds one to an issue and a pull request through the same endpoint and adding it twice keeps one.
    private const string LABEL = GitHubOpenBlockers::LABEL;

    public function __construct(
        private GitHubLabelWrites $writes,
        private WatchedRepositories $repositories,
        private GitHubOpenBlockers $open,
        private GitHubBlockerLabelings $labelings,
        private GitHubCiStartNudges $pulls,
    ) {
    }

    #[Override]
    public function markBlocker(string $project, int $issue, ChangeId $change): void
    {
        $repository = $this->repositoryOf($project);
        $pullRequest = $this->pullRequestIn($repository, $change);
        $this->refuseUnlessAPair($issue, $pullRequest);

        $this->writes->add($repository->path().'/issues/'.$issue, self::LABEL);
        $this->writes->add($pullRequest->issuePath(), self::LABEL);
    }

    // A change of another repository is no pull request of the listing, so every listed blocker counts besides it. Only a mark Intakt's own App applied counts, because a label a person or another bot adds orders nothing (docs/design/05-architecture/04-labels.md); an event history that cannot be read throws, so the head takes the ordinary path.
    #[Override]
    public function openBlockerBesides(string $project, ChangeId $change): ?ChangeId
    {
        $repository = $this->repositories->addressOf($project);
        $own = $this->ownNumberIn($repository, $change);
        $blocker = array_find($this->open->pullRequestsIn($repository), fn (int $number): bool => $number !== $own && $this->labelings->lastAppliedByIntakt($repository, $number));

        return null === $blocker ? null : $repository->pullRequest($blocker);
    }

    // Only a pull request of the project's own repository, read without following a redirect, and its merge commit checked, because the answer is untrusted and a wrong commit would let a head through that lacks the fix.
    #[Override]
    public function mergeCommitOf(string $project, ChangeId $blocker): ?CommitId
    {
        $pullRequest = $this->pullRequestIn($this->repositories->addressOf($project), $blocker);
        $pull = $this->pulls->pullAt($pullRequest);

        if (BranchChangeState::Merged !== $pullRequest->stateIn($pull)) {
            return null;
        }

        $sha = $pull['merge_commit_sha'] ?? null;

        try {
            return new CommitId(is_string($sha) ? $sha : '');
        } catch (CommitIdMalformed $malformed) {
            throw new ForgeReadFailed(sprintf('GitHub answered the read of merged pull request #%d without a merge commit.', $pullRequest->number), previous: $malformed);
        }
    }

    /**
     * @throws ForgeWriteFailed
     */
    private function repositoryOf(string $project): RepositoryAddress
    {
        try {
            return $this->repositories->addressOf($project);
        } catch (ForgeReadFailed $unknown) {
            throw new ForgeWriteFailed($unknown->getMessage(), $unknown->getCode(), previous: $unknown);
        }
    }

    /**
     * @throws ChangeNotFound
     */
    private function pullRequestIn(RepositoryAddress $repository, ChangeId $change): PullRequestAddress
    {
        $pullRequest = PullRequestAddress::of($change);

        return $pullRequest->isIn($repository) ? $pullRequest : throw ChangeNotFound::named($change);
    }

    // Checked before either write, so a refused pair leaves no half of it marked.
    /**
     * @throws ForgeWriteFailed
     */
    private function refuseUnlessAPair(int $issue, PullRequestAddress $pullRequest): void
    {
        if ($issue < 1) {
            throw new ForgeWriteFailed(sprintf('%d is no issue number.', $issue));
        }
        if ($issue === $pullRequest->number) {
            throw new ForgeWriteFailed(sprintf('The blocker issue #%d is its own pull request.', $issue));
        }
    }

    private function ownNumberIn(RepositoryAddress $repository, ChangeId $change): ?int
    {
        try {
            return $this->pullRequestIn($repository, $change)->number;
        } catch (ChangeNotFound) {
            return null;
        }
    }
}
