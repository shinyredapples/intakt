<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\Domain;

use DateTimeImmutable;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\OpenChange;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(HeadDecision::class)]
#[CoversClass(FailedBoot::class)]
#[UsesClass(ChangeId::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(OpenChange::class)]
final class HeadDecisionTest extends TestCase
{
    public function testAGreenHeadSentBackForAFailedBootStartsNoRound(): void
    {
        $decision = $this->green()->sentBackFor(new FailedBoot('The server did not start.'));

        self::assertSame(HeadAdmission::FailedBoot, $decision->admission);
        self::assertFalse($decision->startsRound());
    }

    public function testAHeadSentBackForAFailedBootKeepsItsChangeAndCarriesTheReason(): void
    {
        $green = $this->green();

        $decision = $green->sentBackFor(new FailedBoot('The server did not start.'));

        self::assertSame($green->change, $decision->change);
        self::assertSame('The server did not start.', $decision->failedBoot?->reason);
    }

    public function testAGreenHeadCarriesNoFailedBootAndStartsARound(): void
    {
        $green = $this->green();

        self::assertNull($green->failedBoot);
        self::assertTrue($green->startsRound());
    }

    public function testAHeadSentBackForAFailedBootGoesBackLikeRedCi(): void
    {
        self::assertTrue($this->green()->sentBackFor(new FailedBoot('The server did not start.'))->goesBack());
        self::assertTrue(new HeadDecision($this->green()->change, HeadAdmission::Red)->goesBack());
    }

    public function testAGreenOrPendingHeadDoesNotGoBack(): void
    {
        self::assertFalse($this->green()->goesBack());
        self::assertFalse(new HeadDecision($this->green()->change, HeadAdmission::Pending)->goesBack());
    }

    public function testAHeadWithAReadAgainTimeIsReadAgain(): void
    {
        self::assertTrue(new HeadDecision($this->green()->change, HeadAdmission::Red, new DateTimeImmutable('2026-11-13T10:01:00+00:00'))->isReadAgain());
    }

    public function testAHeadSentBackForAFailedBootIsNotReadAgain(): void
    {
        self::assertFalse($this->green()->sentBackFor(new FailedBoot('The server did not start.'))->isReadAgain());
    }

    public function testAHeadThatWaitsForItsBootRetryStartsNoRoundAndIsReadAgainAtItsTime(): void
    {
        $retryAt = new DateTimeImmutable('2026-11-13T10:01:00+00:00');

        $decision = $this->green()->bootsAgainAt(new FailedBoot('no answer'), $retryAt);

        self::assertFalse($decision->startsRound());
        self::assertTrue($decision->goesBack());
        self::assertSame($retryAt, $decision->readAgainAt);
    }

    public function testAHeadThatKeepsItsRetryIsReadAgainLaterButStaysPromisedItsOldTime(): void
    {
        $promisedAt = new DateTimeImmutable('2026-11-13T10:01:00+00:00');
        $readAgainAt = new DateTimeImmutable('2026-11-13T10:05:00+00:00');

        $decision = $this->green()->keepsItsRetry(new FailedBoot('no answer'), $promisedAt, $readAgainAt);

        self::assertFalse($decision->startsRound());
        self::assertSame([$readAgainAt, $promisedAt], [$decision->readAgainAt, $decision->promisedAt()]);
    }

    public function testAHeadThatWaitsForItsBootRetryIsPromisedTheTimeItIsReadAgain(): void
    {
        $retryAt = new DateTimeImmutable('2026-11-13T10:01:00+00:00');

        self::assertSame($retryAt, $this->green()->bootsAgainAt(new FailedBoot('no answer'), $retryAt)->promisedAt());
    }

    public function testOnlyAHeadThatKeepsItsRetryWaitsForMain(): void
    {
        $at = new DateTimeImmutable('2026-11-13T10:01:00+00:00');
        $boot = new FailedBoot('no answer');

        self::assertTrue($this->green()->keepsItsRetry($boot, $at, $at)->waitsForMain());
        self::assertFalse($this->green()->bootsAgainAt($boot, $at)->waitsForMain());
        self::assertFalse($this->green()->sentBackFor($boot)->waitsForMain());
        self::assertFalse($this->green()->waitsForMain());
    }

    public function testOnlyAGreenHeadTheLaneDidNotAdmitByAgeHasGreenCi(): void
    {
        $readAgainAt = new DateTimeImmutable('2026-11-13T10:01:00+00:00');

        self::assertTrue($this->green()->hasGreenCi());
        self::assertFalse($this->green()->startingByAge($readAgainAt)->hasGreenCi());
        self::assertFalse(new HeadDecision($this->green()->change, HeadAdmission::Pending)->startingByAge($readAgainAt)->hasGreenCi());
    }

    // Read from the harness itself, because the retry hangs on its exact words, and a reworded harness would end the retry without a failing test.
    public function testTheEmptyLogTimeoutIsWordedAsTheHarnessWordsIt(): void
    {
        $harness = (string) file_get_contents(__DIR__.'/../../../../bin/instance');

        self::assertSame(1, preg_match('/const int BOOT_SECONDS = (\d+);/', $harness, $seconds));
        self::assertSame(1, preg_match("/failed\\('(no answer within )'\\.self::BOOT_SECONDS\\.'( seconds: )'\\.\\\$this->logSummary\\(\\)\\)/", $harness, $answer));
        self::assertSame(1, preg_match("/if \\(\\[\\] === \\\$lines\\) \\{\\s+return '([^']+)';/", $harness, $empty));
        self::assertTrue(new FailedBoot(($answer[1] ?? '').($seconds[1] ?? '').($answer[2] ?? '').($empty[1] ?? ''))->isEmptyLogTimeout());
    }

    private function green(): HeadDecision
    {
        return new HeadDecision(new OpenChange(new ChangeId('7'), new CommitId(str_repeat('b', 40)), new DateTimeImmutable('2026-11-13T10:00:00+00:00')), HeadAdmission::Green);
    }
}
