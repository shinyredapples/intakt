<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\OwedRework;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Review\Contract\ChangeRequests;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiGateEvidence;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(KindsOfReworks::class)]
final class KindsOfReworksTest extends TestCase
{
    public function testAHeadThatIsSentBackIsASentBackRework(): void
    {
        $kinds = $this->kinds(OwedRework::SentBack, false)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::SentBackRework], $kinds);
    }

    public function testAHeadThatConflictsWithItsBaseAndIsNotSentBackIsAMergeOfMain(): void
    {
        $kinds = $this->kinds(null, true)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::MergeOfMain], $kinds);
    }

    public function testAHeadThatIsNeitherSentBackNorInConflictIsOtherWork(): void
    {
        $kinds = $this->kinds(null, false)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::Other], $kinds);
    }

    public function testAHeldHeadWhoseBlockerMergedIsAMergeOfMainThoughItsOldRunsAreRed(): void
    {
        self::assertSame(OpenPullRequestWork::MergeOfMain, $this->kindOfHandedOnHead($this->checksShowing(CiRunState::Failed), 'audit', false));
    }

    public function testAHandedOnHeadThatFailsMoreThanTheAuditIsASentBackRework(): void
    {
        self::assertSame(OpenPullRequestWork::SentBackRework, $this->kindOfHandedOnHead($this->checksShowing(CiRunState::Failed), null, false));
    }

    public function testAHandedOnHeadWithOnlyAChangeRequestIsAMergeOfMain(): void
    {
        self::assertSame(OpenPullRequestWork::MergeOfMain, $this->kindOfHandedOnHead($this->checksShowing(CiRunState::Succeeded), null, true));
    }

    public function testAHandedOnHeadWhoseFailurePassesOnARerunIsRankedFromItsFirstCiRead(): void
    {
        $reads = 0;
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturnCallback(function () use (&$reads): CiState {
            return $this->ciStateOfPullSeven(1 === ++$reads ? CiRunState::Failed : CiRunState::Succeeded);
        });

        $kind = $this->kindOfHandedOnHead($checks, null, false);

        self::assertSame([OpenPullRequestWork::SentBackRework, 1], [$kind, $reads]);
    }

    public function testTheHandOverIsAskedAboutTheHeadTheBranchListingShowed(): void
    {
        $asked = null;
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('reworkOwedOn')->willReturnCallback(static function (string $project, OpenChange $change) use (&$asked): OwedRework {
            $asked = $change;

            return OwedRework::MergeOfMain;
        });

        new KindsOfReworks($heads, self::createStub(BaseConflicts::class))->of('app', [3 => $this->pull(7)]);

        self::assertInstanceOf(OpenChange::class, $asked);
        self::assertSame(['https://github.com/acme/app/pull/7', str_repeat('b', 40)], [$asked->id->value, $asked->head->hash]);
    }

    public function testEachTaskGetsTheKindOfItsOwnPullRequest(): void
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('reworkOwedOn')->willReturnCallback(static fn (string $project, OpenChange $change): ?OwedRework => str_ends_with($change->id->value, '/103') ? OwedRework::SentBack : null);
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willReturnCallback(static fn (string $project, BranchPullRequest $pull): bool => 102 === $pull->number);

        $kinds = new KindsOfReworks($heads, $conflicts)->of('app', [1 => $this->pull(101), 2 => $this->pull(102), 3 => $this->pull(103)]);

        self::assertSame([1 => OpenPullRequestWork::Other, 2 => OpenPullRequestWork::MergeOfMain, 3 => OpenPullRequestWork::SentBackRework], $kinds);
    }

    public function testTheSentBackRuleIsAskedAboutTheHeadTheBranchListingShowed(): void
    {
        $asked = null;
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('reworkOwedOn')->willReturnCallback(static function (string $project, OpenChange $change) use (&$asked): OwedRework {
            $asked = $change;

            return OwedRework::SentBack;
        });

        new KindsOfReworks($heads, self::createStub(BaseConflicts::class))->of('app', [3 => $this->pull(7)]);

        self::assertInstanceOf(OpenChange::class, $asked);
        self::assertSame(['https://github.com/acme/app/pull/7', str_repeat('b', 40)], [$asked->id->value, $asked->head->hash]);
    }

    public function testASentBackHeadIsNotAskedWhetherItConflicts(): void
    {
        $conflicts = $this->createMock(BaseConflicts::class);
        $conflicts->expects(self::never())->method('conflictsWithBase');
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('reworkOwedOn')->willReturn(OwedRework::SentBack);

        new KindsOfReworks($heads, $conflicts)->of('app', [3 => $this->pull(7)]);
    }

    public function testAConflictReadThatFailsFailsTheRankingInsteadOfCountingAsOtherWork(): void
    {
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub has not said whether pull request #7 merges with its base.'));

        $this->expectException(ForgeReadFailed::class);

        new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts)->of('app', [3 => $this->pull(7)]);
    }

    private function kinds(?OwedRework $owed, bool $conflicts): KindsOfReworks
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('reworkOwedOn')->willReturn($owed);
        $base = self::createStub(BaseConflicts::class);
        $base->method('conflictsWithBase')->willReturn($conflicts);

        return new KindsOfReworks($heads, $base);
    }

    private function checksShowing(CiRunState $state): HeadChecks
    {
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturn($this->ciStateOfPullSeven($state));

        return $checks;
    }

    // With the rework's own rule, because the pick and the decision must rank one hand-over alike.
    private function kindOfHandedOnHead(HeadChecks $checks, ?string $soleFailedGate, bool $asked): OpenPullRequestWork
    {
        $pull = $this->pull(7);
        $change = new ChangeId($pull->url);
        $ledger = new InMemoryLedger();
        $merges = new BlockerMergeRequests($ledger);
        self::assertTrue($merges->record(new BlockerMerge('app', $change, $pull->head, $change, $pull->head, 'audit'), BlockerMergeRoute::MergeMain));
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('areAskedOn')->willReturn($asked);
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn($soleFailedGate);

        return new KindsOfReworks(new SentBackHead($checks, $requests, $merges, $evidence, new WatchedHeads($ledger)), self::createStub(BaseConflicts::class))->of('app', [3 => $pull])[3];
    }

    private function ciStateOfPullSeven(CiRunState $state): CiState
    {
        $pull = $this->pull(7);

        return new CiState($pull->head, [new CiRun(new CiRunOrigin('ci', 'pull_request', new ChangeId($pull->url)), $state, $pull->updatedAt)]);
    }

    private function pull(int $number): BranchPullRequest
    {
        return new BranchPullRequest($number, 'feat/3-x', 'ana', new DateTimeImmutable('2026-11-10T10:00:00Z'), '', 'https://github.com/acme/app/pull/'.$number, new CommitId(str_repeat('b', 40)));
    }
}
