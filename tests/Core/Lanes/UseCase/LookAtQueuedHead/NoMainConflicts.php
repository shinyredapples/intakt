<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Infrastructure\ReviewLaneHeads;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\ConflictingFiles;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\TakeConflictPath;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\GitHubForge\Contract\KeyedComment;
use Intakt\Plugin\GitHubForge\Contract\TaskComments;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use LogicException;
use Psr\Log\NullLogger;

// For the lane tests that judge CI only: the forge reports no head in conflict with main, so the conflict path never runs, and a step of it would fail the test loudly.
final class NoMainConflicts
{
    public static function create(ReviewLaneHeads $heads): TakeConflictPath
    {
        return new TakeConflictPath(self::noConflicts(), self::noIssues(), new ConflictingFiles([], self::noComparison()), self::noComments(), $heads, new InMemoryLedger(), new NullLogger());
    }

    private static function noConflicts(): HeadConflicts
    {
        return new class implements HeadConflicts {
            public function conflictsAtHead(string $project, ChangeId $change, CommitId $head): bool
            {
                return false;
            }

            public function mergesIntoMain(string $project, ChangeId $change, CommitId $head): bool
            {
                throw new LogicException('No lane asks whether a head is ready for the owner.');
            }
        };
    }

    private static function noIssues(): IssueOfChange
    {
        return new class implements IssueOfChange {
            public function issueOf(string $project, ChangeId $change): ?int
            {
                throw new LogicException('No issue is read without a conflict.');
            }
        };
    }

    private static function noComparison(): ChangedFilesBetween
    {
        return new class implements ChangedFilesBetween {
            public function changedFilesBetween(string $project, CommitRange $commits): ?ChangedFiles
            {
                throw new LogicException('No commits are compared without a conflict.');
            }
        };
    }

    private static function noComments(): TaskComments
    {
        return new class implements TaskComments {
            public function postOnce(string $project, int $number, KeyedComment $comment): void
            {
                throw new LogicException('No notice is posted without a conflict.');
            }
        };
    }
}
