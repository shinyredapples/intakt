<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ComparedPaths;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\PhpGate\Infrastructure\PhpGate;
use LogicException;
use Psr\Log\NullLogger;

// For the looks that are about the lane and not about blockers: no pull request has a known issue, so the detection reads and marks nothing, and a read or a mark it tried anyway fails the test.
final readonly class NoBlockerDetection
{
    public static function detection(): MarkConfirmedBlocker
    {
        return self::asking(self::noIssues());
    }

    // Stops at the issue read, so a test can count which looks asked for detection at all.
    public static function asking(IssueOfChange $issues): MarkConfirmedBlocker
    {
        return new MarkConfirmedBlocker($issues, [], self::noEvidence(), self::noComparison(), new PhpGate(), self::noMarks(), new NullLogger());
    }

    private static function noIssues(): IssueOfChange
    {
        return new class implements IssueOfChange {
            public function issueOf(string $project, ChangeId $change): ?int
            {
                return null;
            }
        };
    }

    private static function noEvidence(): CiGateEvidence
    {
        return new class implements CiGateEvidence {
            public function failedGatesOnBranch(string $project, ForgeBranch $branch): array
            {
                throw new LogicException('No look about the lane reads main\'s gate evidence.');
            }

            public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
            {
                throw new LogicException('No look about the lane reads a head\'s gate evidence.');
            }

            public function gatePassesOfChange(string $project, ChangeId $change, CommitId $head): array
            {
                throw new LogicException('No look about the lane reads a head\'s gate passes.');
            }
        };
    }

    private static function noComparison(): ComparedPaths
    {
        return new class implements ComparedPaths {
            public function changedSince(string $project, CommitId $base, CommitId $head): Paths
            {
                throw new LogicException('No look about the lane compares heads.');
            }

            public function differingBetween(string $project, CommitRange $commits, Paths $paths): Paths
            {
                throw new LogicException('No look about the lane compares file contents.');
            }
        };
    }

    private static function noMarks(): BlockerMarks
    {
        return new class implements BlockerMarks {
            public function markBlocker(string $project, int $issue, ChangeId $change): void
            {
                throw new LogicException('No look about the lane marks a blocker.');
            }
        };
    }
}
