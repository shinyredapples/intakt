<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\InterruptedMerges;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\FindUntouchedGateFailures;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\HoldForOpenBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MergeMainAfterBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use LogicException;
use Psr\Log\NullLogger;

// For the lane tests that judge admission only: no build of theirs opened a pull request, so blocker detection stops before any forge read, and a read or a write would fail the test loudly.
final class NoBlockerDetection
{
    public static function create(): MarkConfirmedBlocker
    {
        return new MarkConfirmedBlocker(self::noIssues(), [], self::noEvidence(), new FindUntouchedGateFailures(self::noListing(), self::noComparison(), self::noEvidence()), self::noMarks(), new NullLogger());
    }

    // No blocker is open and none ever held a head, so a red head goes back as usual and no gate evidence, blocker state or head is read.
    public static function holding(ReviewLaneHeads $heads): HoldForOpenBlocker
    {
        return new HoldForOpenBlocker(self::noMarks(), self::noEvidence(), new NullLogger(), $heads, self::afterMerge($heads, self::noMarks()));
    }

    // With the caller's marks, for a test whose blocker is never handed on: no head was handed over before, none is read, and a hand-over or notice fails the test, because a test without a blocker must never reach one.
    public static function afterMerge(ReviewLaneHeads $heads, BlockerMarks $marks): MergeMainAfterBlocker
    {
        return new MergeMainAfterBlocker($marks, self::noHeads(), self::noIssues(), self::noHandOvers(), self::noInterruptions(), self::noComments(), $heads, new NullLogger(), new InMemoryLedger());
    }

    private static function noHeads(): ChangeHeads
    {
        return new class implements ChangeHeads {
            public function isHeadOf(string $project, ChangeId $change, CommitId $head): bool
            {
                throw new LogicException('No head is read while no blocker held it.');
            }
        };
    }

    private static function noHandOvers(): BlockerMerges
    {
        return new class implements BlockerMerges {
            public function record(BlockerMerge $merge, BlockerMergeRoute $route): bool
            {
                throw new LogicException('No head is handed on while no blocker that held it merged.');
            }

            public function isRecordedFor(string $project, ChangeId $change, CommitId $head): bool
            {
                return false;
            }

            public function isOutstanding(string $project, OpenChange $change): bool
            {
                throw new LogicException('The lane never asks whether a merge of main is outstanding.');
            }
        };
    }

    private static function noInterruptions(): InterruptedMerges
    {
        return new class implements InterruptedMerges {
            public function handOver(string $project, ChangeId $change, CommitId $head): void
            {
                throw new LogicException('No merge of main is cut off while no head was handed on.');
            }
        };
    }

    private static function noComments(): TaskComments
    {
        return new class implements TaskComments {
            public function postOnce(string $project, int $number, KeyedComment $comment): void
            {
                throw new LogicException('No notice is posted while no blocker that held the head merged.');
            }
        };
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

            public function openBlockerBesides(string $project, ChangeId $change): ?ChangeId
            {
                return null;
            }

            public function mergeCommitOf(string $project, ChangeId $blocker): ?CommitId
            {
                throw new LogicException('No blocker merge is read while no blocker held the head.');
            }
        };
    }
}
