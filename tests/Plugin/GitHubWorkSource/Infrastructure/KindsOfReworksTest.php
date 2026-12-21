<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubWorkSource\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Build\Contract\BlockerMerges;
use Intakt\Core\Build\Contract\SentBackHeads;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\GitHubForge\Contract\BaseConflicts;
use Intakt\Plugin\GitHubForge\Contract\BranchPullRequest;
use Intakt\Plugin\GitHubWorkSource\Domain\OpenPullRequestWork;
use Intakt\Plugin\GitHubWorkSource\Infrastructure\KindsOfReworks;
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
        $conflicts = $this->createMock(BaseConflicts::class);
        $conflicts->expects(self::never())->method('conflictsWithBase');
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturn(true);

        $kinds = new KindsOfReworks($heads, $conflicts, $this->handedOver(true))->of('app', [3 => $this->pull(7)]);

        self::assertSame([3 => OpenPullRequestWork::MergeOfMain], $kinds);
    }

    public function testTheHandOverIsAskedAboutTheHeadTheBranchListingShowed(): void
    {
        $asked = null;
        $merges = self::createStub(BlockerMerges::class);
        $merges->method('isOutstanding')->willReturnCallback(static function (string $project, OpenChange $change) use (&$asked): bool {
            $asked = $change;

            return false;
        });

        new KindsOfReworks(self::createStub(SentBackHeads::class), self::createStub(BaseConflicts::class), $merges)->of('app', [3 => $this->pull(7)]);

        self::assertInstanceOf(OpenChange::class, $asked);
        self::assertSame(['https://github.com/acme/app/pull/7', str_repeat('b', 40)], [$asked->id->value, $asked->head->hash]);
    }

    public function testEachTaskGetsTheKindOfItsOwnPullRequest(): void
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturnCallback(static fn (string $project, OpenChange $change): bool => str_ends_with($change->id->value, '/103'));
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willReturnCallback(static fn (string $project, BranchPullRequest $pull): bool => 102 === $pull->number);

        $kinds = new KindsOfReworks($heads, $conflicts, $this->handedOver(false))->of('app', [1 => $this->pull(101), 2 => $this->pull(102), 3 => $this->pull(103)]);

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

        new KindsOfReworks($heads, self::createStub(BaseConflicts::class), $this->handedOver(false))->of('app', [3 => $this->pull(7)]);

        self::assertInstanceOf(OpenChange::class, $asked);
        self::assertSame(['https://github.com/acme/app/pull/7', str_repeat('b', 40)], [$asked->id->value, $asked->head->hash]);
    }

    public function testASentBackHeadIsNotAskedWhetherItConflicts(): void
    {
        $conflicts = $this->createMock(BaseConflicts::class);
        $conflicts->expects(self::never())->method('conflictsWithBase');
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturn(true);

        new KindsOfReworks($heads, $conflicts, $this->handedOver(false))->of('app', [3 => $this->pull(7)]);
    }

    public function testAConflictReadThatFailsFailsTheRankingInsteadOfCountingAsOtherWork(): void
    {
        $conflicts = self::createStub(BaseConflicts::class);
        $conflicts->method('conflictsWithBase')->willThrowException(new ForgeReadFailed('GitHub has not said whether pull request #7 merges with its base.'));

        $this->expectException(ForgeReadFailed::class);

        new KindsOfReworks(self::createStub(SentBackHeads::class), $conflicts, $this->handedOver(false))->of('app', [3 => $this->pull(7)]);
    }

    private function kinds(bool $sentBack, bool $conflicts): KindsOfReworks
    {
        $heads = self::createStub(SentBackHeads::class);
        $heads->method('isSentBack')->willReturn($sentBack);
        $base = self::createStub(BaseConflicts::class);
        $base->method('conflictsWithBase')->willReturn($conflicts);

        return new KindsOfReworks($heads, $base, $this->handedOver(false));
    }

    private function handedOver(bool $outstanding): BlockerMerges
    {
        $merges = self::createStub(BlockerMerges::class);
        $merges->method('isOutstanding')->willReturn($outstanding);

        return $merges;
    }

    private function pull(int $number): BranchPullRequest
    {
        return new BranchPullRequest($number, 'feat/3-x', 'ana', new DateTimeImmutable('2026-11-10T10:00:00Z'), '', 'https://github.com/acme/app/pull/'.$number, new CommitId(str_repeat('b', 40)));
    }
}
