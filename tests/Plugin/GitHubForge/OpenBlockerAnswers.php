<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use NoDiscard;

// The real marks with the open blocker read as a yes or no, because most tests of that read judge only whether a mark counts.
final readonly class OpenBlockerAnswers implements BlockerMarks
{
    public function __construct(
        private BlockerMarks $marks,
    ) {
    }

    #[NoDiscard]
    public function hasOpenBlockerBesides(string $project, ChangeId $change): bool
    {
        return $this->openBlockerBesides($project, $change) instanceof ChangeId;
    }

    public function markBlocker(string $project, int $issue, ChangeId $change): void
    {
        $this->marks->markBlocker($project, $issue, $change);
    }

    public function openBlockerBesides(string $project, ChangeId $change): ?ChangeId
    {
        return $this->marks->openBlockerBesides($project, $change);
    }

    public function mergeCommitOf(string $project, ChangeId $blocker): ?CommitId
    {
        return $this->marks->mergeCommitOf($project, $blocker);
    }
}
