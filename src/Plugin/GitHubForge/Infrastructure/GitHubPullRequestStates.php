<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use DateTimeImmutable;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Override;

// Through the CI start nudges' read, because it already confirms that GitHub answered with this pull request of the project's own repository.
final readonly class GitHubPullRequestStates implements PullRequestStates
{
    public function __construct(
        private GitHubCiStartNudges $pulls,
        private GitHubMoments $moments,
    ) {
    }

    #[Override]
    public function stateOf(string $project, ChangeId $change): ?BranchChangeState
    {
        return $this->addressOf($change) instanceof PullRequestAddress ? $this->pulls->stateOf($project, $change) : null;
    }

    // One read for the state and the moment, so both describe the same answer.
    #[Override]
    public function mergedAt(string $project, ChangeId $change): ?DateTimeImmutable
    {
        $address = $this->addressOf($change);

        if (!$address instanceof PullRequestAddress) {
            return null;
        }

        $pull = $this->pulls->pullOf($project, $change);

        return BranchChangeState::Merged === $address->stateIn($pull) ? $this->mergeMomentIn($pull, $address) : null;
    }

    private function addressOf(ChangeId $change): ?PullRequestAddress
    {
        try {
            return PullRequestAddress::of($change);
        } catch (ChangeNotFound) {
            return null;
        }
    }

    // A failed read and never null, because null would report a merged pull request as not merged.
    /**
     * @param array<mixed> $pull
     *
     * @throws ForgeReadFailed
     */
    private function mergeMomentIn(array $pull, PullRequestAddress $address): DateTimeImmutable
    {
        $mergedAt = $pull['merged_at'] ?? null;

        return is_string($mergedAt) ? $this->moments->parse($mergedAt) : throw new ForgeReadFailed(sprintf('GitHub answered the read of merged pull request #%d without the moment of its merge.', $address->number));
    }
}
