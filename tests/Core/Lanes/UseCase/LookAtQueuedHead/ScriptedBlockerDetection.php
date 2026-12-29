<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\LookAtQueuedHead;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Lanes\Infrastructure\LedgerMarkedBlockers;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\FindUntouchedGateFailures;
use Intakt\Core\Lanes\UseCase\LookAtQueuedHead\MarkConfirmedBlocker;
use Intakt\Plugin\Forge\Contract\BlockerMarks;
use Intakt\Plugin\Forge\Contract\BranchChange;
use Intakt\Plugin\Forge\Contract\BranchRestore;
use Intakt\Plugin\Forge\Contract\ChangedFiles;
use Intakt\Plugin\Forge\Contract\ChangedFilesBetween;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitRange;
use Intakt\Plugin\Forge\Contract\FailedCiGate;
use Intakt\Plugin\Forge\Contract\ForgeBranch;
use Intakt\Plugin\Forge\Contract\ForgeBranches;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use Intakt\Plugin\Forge\Contract\OpenChangesAboveReserve;
use Intakt\Plugin\Forge\Contract\ProjectForgeBranches;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use LogicException;
use Psr\Log\NullLogger;

// For the lane tests that judge the order of admission: main's own CI fails the audit at 09:00 and the fix's audit passes from 09:30, so only the project whose change has an issue (#4870, fixed by #4871) is confirmed a blocker, and every other head is left unread.
final class ScriptedBlockerDetection
{
    public const int ISSUE = 4870;
    public const string MAIN_HEAD = '4870aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public static function confirming(string $project): MarkConfirmedBlocker
    {
        return new MarkConfirmedBlocker(self::issueOf($project), [self::main()], self::mainFailsTheAudit(), new FindUntouchedGateFailures(self::noListing(), self::noListing(), self::noComparison(), self::mainFailsTheAudit()), self::marks(), new NullLogger(), new LedgerMarkedBlockers(new InMemoryLedger(), new NullLogger()));
    }

    private static function issueOf(string $blocker): IssueOfChange
    {
        return new readonly class($blocker) implements IssueOfChange {
            public function __construct(private string $blocker)
            {
            }

            public function issueOf(string $project, ChangeId $change): ?int
            {
                return $this->blocker === $project ? ScriptedBlockerDetection::ISSUE : null;
            }
        };
    }

    private static function main(): ProjectForgeBranches
    {
        return new class implements ProjectForgeBranches {
            public function of(string $project): ForgeBranches
            {
                return new class implements ForgeBranches {
                    public function branches(): array
                    {
                        return [new ForgeBranch(
                            'main',
                            new CommitId(ScriptedBlockerDetection::MAIN_HEAD),
                            isDefault: true,
                            isProtected: true,
                            isSymbolic: false,
                        )];
                    }

                    public function changeOf(ForgeBranch $branch): ?BranchChange
                    {
                        throw new LogicException('Detection reads no branch change.');
                    }

                    public function hasCommitByAPerson(ForgeBranch $branch, string $intaktIdentity): bool
                    {
                        throw new LogicException('Detection reads no commit author.');
                    }

                    public function delete(ForgeBranch $branch): void
                    {
                        throw new LogicException('Detection deletes no branch.');
                    }

                    public function restore(BranchRestore $restore): void
                    {
                        throw new LogicException('Detection restores no branch.');
                    }
                };
            }
        };
    }

    private static function mainFailsTheAudit(): CiGateEvidence
    {
        return new class implements CiGateEvidence {
            public function failedGatesOnBranch(string $project, ForgeBranch $branch): array
            {
                return [new FailedCiGate('audit', $branch->head, new CiRunOrigin('CI', 'schedule', null), new DateTimeImmutable('2026-12-06T09:00:00Z'))];
            }

            public function failedGatesOfChange(string $project, ChangeId $change, CommitId $head): array
            {
                throw new LogicException('Main\'s own failure is enough; no other head is read.');
            }

            public function gatePassStartedAt(string $project, ChangeId $change, CommitId $head): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-12-06T09:30:00Z');
            }

            public function soleFailedGateOf(string $project, ChangeId $change, CommitId $head): ?string
            {
                throw new LogicException('Detection reads no red head.');
            }
        };
    }

    private static function noListing(): OpenChanges&OpenChangesAboveReserve
    {
        return new class implements OpenChanges, OpenChangesAboveReserve {
            public function listOpen(string $project, ?string $validator): OpenChangeListing
            {
                throw new LogicException('Main\'s own failure is enough; no other pull request is listed.');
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
                throw new LogicException('Main\'s own failure is enough; no commits are compared.');
            }
        };
    }

    private static function marks(): BlockerMarks
    {
        return new class implements BlockerMarks {
            public function markBlocker(string $project, int $issue, ChangeId $change): void
            {
            }

            public function openBlockerBesides(string $project, ChangeId $change): ?ChangeId
            {
                throw new LogicException('Detection reads no open blocker.');
            }

            public function mergeCommitOf(string $project, ChangeId $blocker): ?CommitId
            {
                throw new LogicException('Detection reads no blocker merge.');
            }
        };
    }
}
