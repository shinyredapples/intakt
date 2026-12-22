<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BlockerMerge;
use Intakt\Core\Build\Contract\BlockerMergeRoute;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Core\Build\UseCase\ReworkPullRequest\BlockerMergeRequests;
use Intakt\Core\Build\UseCase\ReworkPullRequest\SentBackHead;
use Intakt\Core\Review\Contract\ChangeRequests;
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
        $kinds = $this->kinds(true, false)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::SentBackRework], $kinds);
    }

    public function testAHeadThatConflictsWithItsBaseAndIsNotSentBackIsAMergeOfMain(): void
    {
        $kinds = $this->kinds(false, true)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::MergeOfMain], $kinds);
    }

    public function testAHeadThatIsNeitherSentBackNorInConflictIsOtherWork(): void
    {
        $kinds = $this->kinds(false, false)->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::Other], $kinds);
    }

    public function testAHeldHeadWhoseBlockerMergedIsAMergeOfMainThoughItsOldRunsAreRed(): void
    {
        self::assertSame(OpenPullRequestWork::MergeOfMain, $this->kindOfHandedOnHead(CiRunState::Failed, 'audit', false));
    }

    public function testAHandedOnHeadThatFailsMoreThanTheAuditIsASentBackRework(): void
    {
        self::assertSame(OpenPullRequestWork::SentBackRework, $this->kindOfHandedOnHead(CiRunState::Failed, null, false));
    }

    public function testAHandedOnHeadWithOnlyAChangeRequestIsAMergeOfMain(): void
    {
        self::assertSame(OpenPullRequestWork::MergeOfMain, $this->kindOfHandedOnHead(CiRunState::Succeeded, null, true));
    }

    public function testTheHandOverIsAskedAboutTheHeadTheBranchListingShowed(): void
    {
        $asked = null;
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('owesMergeOfMain')->willReturnCallback(static function (string $project, OpenChange $change) use (&$asked): bool {
            $asked = $change;

            return false;
        });

        new KindsOfReworks($heads, self::createStub(BaseConflicts::class))->of('app', [3 => $this->pull(7)]);

        self::assertInstanceOf(OpenChange::class, $asked);
        self::assertSame(['https://github.com/acme/app/pull/7', str_repeat('b', 40)], [$asked->id->value, $asked->head->hash]);
    }

    public function testEachTaskGetsTheKindOfItsOwnPullRequest(): void
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturnCallback(static fn (string $project, OpenChange $change): bool => str_ends_with($change->id->value, '/103'));
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willReturnCallback(static fn (string $project, BranchPullRequest $pull): bool => 102 === $pull->number);

        $kinds = new KindsOfReworks($heads, $conflicts)->of('app', [1 => $this->pull(101), 2 => $this->pull(102), 3 => $this->pull(103)]);

        self::assertSame([1 => OpenPullRequestWork::Other, 2 => OpenPullRequestWork::MergeOfMain, 3 => OpenPullRequestWork::SentBackRework], $kinds);
    }

    public function testTheSentBackRuleIsAskedAboutTheHeadTheBranchListingShowed(): void
    {
        $asked = null;
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturnCallback(static function (string $project, OpenChange $change) use (&$asked): bool {
            $asked = $change;

            return false;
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
        $heads->method('isSentBack')->willReturn(true);

        new KindsOfReworks($heads, $conflicts)->of('app', [3 => $this->pull(7)]);
    }

    public function testAConflictReadThatFailsFailsTheRankingInsteadOfCountingAsOtherWork(): void
    {
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub has not said whether pull request #7 merges with its base.'));

        $this->expectException(ForgeReadFailed::class);

        new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts)->of('app', [3 => $this->pull(7)]);
    }

    private function kinds(bool $sentBack, bool $conflicts): KindsOfReworks
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturn($sentBack);
        $base = self::createStub(BaseConflicts::class);
        $base->method('conflictsWithBase')->willReturn($conflicts);

        return new KindsOfReworks($heads, $base);
    }

    // With the rework's own rule, because the pick and the decision must rank one hand-over alike.
    private function kindOfHandedOnHead(CiRunState $state, ?string $soleFailedGate, bool $asked): OpenPullRequestWork
    {
        $pull = $this->pull(7);
        $change = new ChangeId($pull->url);
        $merges = new BlockerMergeRequests(new InMemoryLedger());
        self::assertTrue($merges->record(new BlockerMerge('app', $change, $pull->head, $change, $pull->head, 'audit'), BlockerMergeRoute::MergeMain));
        $checks = self::createStub(HeadChecks::class);
        $checks->method('ciStateOf')->willReturn(new CiState($pull->head, [new CiRun(new CiRunOrigin('ci', 'pull_request', $change), $state, $pull->updatedAt)]));
        $requests = self::createStub(ChangeRequests::class);
        $requests->method('areAskedOn')->willReturn($asked);
        $evidence = self::createStub(CiGateEvidence::class);
        $evidence->method('soleFailedGateOf')->willReturn($soleFailedGate);

        return new KindsOfReworks(new SentBackHead($checks, $requests, $merges, $evidence), self::createStub(BaseConflicts::class))->of('app', [3 => $pull])[3];
    }

    private function pull(int $number): BranchPullRequest
    {
        return new BranchPullRequest($number, 'feat/3-x', 'ana', new DateTimeImmutable('2026-11-10T10:00:00Z'), '', 'https://github.com/acme/app/pull/'.$number, new CommitId(str_repeat('b', 40)));
    }
}
