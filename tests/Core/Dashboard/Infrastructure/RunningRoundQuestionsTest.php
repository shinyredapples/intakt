<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReworkQuestion;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Dashboard\Infrastructure\RunningRoundQuestions;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewStatus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(RunningRoundQuestions::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(RoundPlace::class)]
#[UsesClass(ReworkQuestion::class)]
final class RunningRoundQuestionsTest extends TestCase
{
    public function testARunningRoundWaitingOnAQuestionHasAnOpenQuestion(): void
    {
        self::assertSame(ReworkQuestion::Open, new RunningRoundQuestions($this->statuses(true))->of($this->running(), ReviewStatus::WaitingOnYou));
    }

    public function testARunningRoundWaitingOnAnOwnerAskWithoutAQuestionHasNone(): void
    {
        self::assertSame(ReworkQuestion::None, new RunningRoundQuestions($this->statuses(false))->of($this->running(), ReviewStatus::WaitingOnYou));
    }

    public function testAJudgedRoundIsNotAskedForAQuestion(): void
    {
        $statuses = $this->createMock(LatestRoundStatus::class);
        $statuses->expects($this->never())->method('heldUpByAQuestion');

        self::assertSame(ReworkQuestion::None, new RunningRoundQuestions($statuses)->of($this->running()->checkedWith([], new DateTimeImmutable('2026-10-28T12:00:00+00:00')), ReviewStatus::WaitingOnYou));
    }

    public function testARunningRoundThatDoesNotWaitOnTheOwnerIsNotAskedForAQuestion(): void
    {
        $statuses = $this->createMock(LatestRoundStatus::class);
        $statuses->expects($this->never())->method('heldUpByAQuestion');

        self::assertSame(ReworkQuestion::None, new RunningRoundQuestions($statuses)->of($this->running(), ReviewStatus::InReview));
    }

    public function testABoardWithoutTheSharedStatusHasNoQuestion(): void
    {
        self::assertSame(ReworkQuestion::None, new RunningRoundQuestions(null)->of($this->running(), ReviewStatus::WaitingOnYou));
    }

    private function statuses(bool $heldUp): LatestRoundStatus
    {
        $statuses = $this->createStub(LatestRoundStatus::class);
        $statuses->method('heldUpByAQuestion')->willReturn($heldUp);

        return $statuses;
    }

    private function running(): ReviewedRound
    {
        return new ReviewedRound(new RoundStart('round-a', 'alpha', 2), new RoundPlace('feat/thing', 1), new DateTimeImmutable('2026-10-28T11:00:00+00:00'), null);
    }
}
