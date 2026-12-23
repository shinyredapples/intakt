<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Driver\PDO\SQLite\Driver;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\ORMSetup;
use Intakt\Core\Build\Contract\InterruptedMerges;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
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
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OpenChangesAboveReserve;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use LogicException;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// For the lane tests that judge admission only: no build of theirs opened a pull request, so blocker detection stops before any forge read, and a read or a write would fail the test loudly.
final class NoBlockerDetection
{
    public static function create(): MarkConfirmedBlocker
    {
        return new MarkConfirmedBlocker(self::noIssues(), [], self::noEvidence(), new FindUntouchedGateFailures(self::noListing(), self::noListing(), self::noComparison(), self::noEvidence()), self::noMarks(), new NullLogger(), new LedgerMarkedBlockers(new InMemoryLedger(), new NullLogger()));
    }

    // No blocker ever held a head, so a red head goes back as usual; the queue has no table, because nothing here may write a hold.
    public static function holding(): HoldForOpenBlocker
    {
        $empty = new class(['memory' => true], new Driver()) extends Connection {
            public function fetchAllAssociative(string $query, array $params = [], array $types = []): array
            {
                return [];
            }
        };
        $config = ORMSetup::createAttributeMetadataConfig([]);
        $config->enableNativeLazyObjects(true);
        $heads = new ReviewLaneHeads(new EntityManager($empty, $config));

        return new HoldForOpenBlocker(self::noMarks(), self::noEvidence(), new NullLogger(), $heads, self::afterMerge($heads, self::noMarks()));
    }

    // For a test whose blocker never merged, so a read of a head, a notice or a recovery fails it.
    public static function afterMerge(ReviewLaneHeads $heads, BlockerMarks $marks): MergeMainAfterBlocker
    {
        $never = new class implements ChangeHeads, InterruptedMerges, TaskComments {
            public function isHeadOf(string $project, ChangeId $change, CommitId $head): bool
            {
                throw new LogicException('No head is read while no blocker that held it merged.');
            }

            public function handOver(string $project, ChangeId $change, CommitId $head): void
            {
                throw new LogicException('No merge of main is cut off while no head was handed on.');
            }

            public function postOnce(string $project, int $number, KeyedComment $comment): void
            {
                throw new LogicException('No notice is posted while no blocker that held the head merged.');
            }
        };

        return new MergeMainAfterBlocker($marks, $never, self::noIssues(), new BlockerMergeRequests(new InMemoryLedger()), $never, $never, $heads, new NullLogger(), new InMemoryLedger(), new LockFactory(new InMemoryStore()));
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

    private static function noListing(): OpenChanges&OpenChangesAboveReserve
    {
        return new class implements OpenChanges, OpenChangesAboveReserve {
            public function listOpen(string $project, ?string $validator): OpenChangeListing
            {
                throw new LogicException('No other pull request is listed without an issue.');
            }

            public function listOpenAboveReserve(string $project): array
            {
                throw new LogicException('Only the audit of main lists every open pull request.');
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
