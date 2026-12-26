<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubWorkSource\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\ReviewTextHoldsSecret;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\OutgoingTextScan;
use Intakt\Plugin\GitHubForge\Contract\PartIssue;
use Intakt\Plugin\GitHubForge\Contract\TaskParts;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;

// Through the filing of split parts, because it already finds an issue whose create answer was lost and holds a lock across the lookup and the create.
final readonly class FollowUpFiling
{
    private const string MARKER = '<!-- intakt:follow-up %s -->';

    public function __construct(
        private TaskParts $parts,
        private OutgoingTextScan $secrets,
    ) {
    }

    // Hashed into the marker, because a key names what an outside party can spell and must not close the comment it stands in.
    /**
     * @throws ForgeReadFailed
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     * @throws ReviewTextHoldsSecret
     */
    public function numberOf(string $project, FollowUpTask $task): int
    {
        if ($this->secrets->findsSecretIn($task->title."\n".$task->body)) {
            throw ReviewTextHoldsSecret::afterRedaction();
        }

        return $this->parts->fileOnce($project, new PartIssue($task->title, $task->body, sprintf(self::MARKER, hash('sha256', $task->key)), new IssueLabels(), $task->since));
    }
}
