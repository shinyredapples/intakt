<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\FindUntouchedGateFailures;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use LogicException;
use Psr\Log\NullLogger;

// For the lane tests that judge admission only: no build of theirs opened a pull request, so blocker detection stops before any forge read, and a read or a write would fail the test loudly.
final class NoBlockerDetection
{
    public static function create(): MarkConfirmedBlocker
    {
        return new MarkConfirmedBlocker(self::noIssues(), [], self::noEvidence(), new FindUntouchedGateFailures(self::noListing(), self::noComparison(), self::noEvidence()), self::noMarks(), new NullLogger());
    }

    // No blocker is open, so a red head goes back as usual and no gate evidence is read.
    public static function holding(): HoldForOpenBlocker
    {
        return new HoldForOpenBlocker(self::noMarks(), self::noEvidence(), new NullLogger());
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
                throw new LogicException('No gate evidence is read without an issue.');
            }

            public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
            {
                throw new LogicException('No gate evidence is read without an issue.');
            }

            public function gatePassStartedAt(string $project, ChangeId $change, CommitId $head): ?DateTimeImmutable
            {
                throw new LogicException('No gate evidence is read without an issue.');
            }

            public function soleFailedGateOf(string $project, ChangeId $change, CommitId $head): ?string
            {
                throw new LogicException('No gate evidence is read while no blocker is open.');
            }
        };
    }

    private static function noListing(): OpenChanges
    {
        return new class implements OpenChanges {
            public function listOpen(string $project, ?string $validator): OpenChangeListing
            {
                throw new LogicException('No other pull request is listed without an issue.');
            }
        };
    }

    private static function noComparison(): ChangedFilesBetween
    {
        return new class implements ChangedFilesBetween {
            public function changedFilesBetween(string $project, CommitRange $commits): ?ChangedFiles
            {
                throw new LogicException('No commits are compared without an issue.');
            }
        };
    }

    private static function noMarks(): BlockerMarks
    {
        return new class implements BlockerMarks {
            public function markBlocker(string $project, int $issue, ChangeId $change): void
            {
                throw new LogicException('Nothing is marked without an issue.');
            }

            public function hasOpenBlockerBesides(string $project, ChangeId $change): bool
            {
                return false;
            }
        };
    }
}
