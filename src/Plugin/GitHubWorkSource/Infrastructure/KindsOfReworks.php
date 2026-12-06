<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;

// Read for the tasks that have an open pull request only, and never kept, because a push or a review changes the answer between two ticks. A merge of main is not told apart yet: no forge read says that a head only needs main merged, so such a head counts as other work.
final readonly class KindsOfReworks
{
    public function __construct(
        private OpenChanges $changes,
        private SentBackHeads $sentBack,
    ) {
    }

    /**
     * @param array<int, BranchPullRequest> $reworks
     *
     * @return array<int, OpenPullRequestWork>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, array $reworks): array
    {
        if ([] === $reworks) {
            return [];
        }

        $open = $this->changes->listOpen($project, null)->changes();
        $kinds = [];
        foreach ($reworks as $task => $pull) {
            $change = array_find($open, static fn (OpenChange $change): bool => (string) $pull->number === ChangeAddress::pullRequestNumber($change->id->value));
            if (!$change instanceof OpenChange) {
                throw new ForgeReadFailed(sprintf('The forge does not list open pull request #%d, so its work cannot be ranked.', $pull->number));
            }

            $kinds[$task] = $this->sentBack->isSentBack($project, $change) ? OpenPullRequestWork::SentBackRework : OpenPullRequestWork::Other;
        }

        return $kinds;
    }
}
