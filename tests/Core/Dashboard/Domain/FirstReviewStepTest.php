<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Domain;

use DateTimeImmutable;
use Intakt\Core\Dashboard\Domain\FirstReviewStep;
use Intakt\Core\Dashboard\Domain\MascotPose;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\RoundPlace;
use Intakt\Core\Dashboard\Domain\RoundStart;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEnds;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(FirstReviewStep::class)]
#[UsesClass(Review::class)]
#[UsesClass(ReviewedRound::class)]
#[UsesClass(RoundStart::class)]
#[UsesClass(RoundPlace::class)]
final class FirstReviewStepTest extends TestCase
{
    use RemovedTeamNames;

    public function testTheFirstRunShowsTheConductingOctopusBeforeAnyReview(): void
    {
        self::assertSame(MascotPose::Conducting, new FirstReviewStep(null, true)->mascot());
    }

    public function testTheFirstRunShowsTheConductingOctopusWhileTheFirstReviewIsInProgress(): void
    {
        self::assertSame(MascotPose::Conducting, new FirstReviewStep(new Review([$this->round()]), true)->mascot());
    }

    public function testTheFirstRunShowsTheConductingOctopusWhenTheFirstReviewWasSentBackForChanges(): void
    {
        self::assertSame(MascotPose::Conducting, new FirstReviewStep(new Review([$this->round()->decidedAs(Decision::Changes)]), true)->mascot());
    }

    public function testTheFirstRunShowsTheConductingOctopusWhenTheFirstReviewWasBlocked(): void
    {
        self::assertSame(MascotPose::Conducting, new FirstReviewStep(new Review([$this->round()->decidedAs(Decision::Blocked)]), true)->mascot());
    }

    public function testTheFirstRunShowsTheConductingOctopusWhileNoRoundOfTheFirstReviewIsApproved(): void
    {
        $review = new Review([$this->round()->decidedAs(Decision::Changes), $this->round(2)->decidedAs(Decision::Blocked), $this->round(3)]);

        self::assertSame(MascotPose::Conducting, new FirstReviewStep($review, true)->mascot());
    }

    public function testTheFirstRunShowsTheBowingOctopusOnceTheFirstReviewIsApproved(): void
    {
        self::assertSame(MascotPose::Bowing, new FirstReviewStep(new Review([$this->round()->decidedAs(Decision::Approve)]), true)->mascot());
    }

    public function testTheFirstRunKeepsTheBowingOctopusWhileARoundAfterTheApprovalRuns(): void
    {
        $review = new Review([$this->round()->decidedAs(Decision::Approve), $this->round(2)]);

        self::assertSame(MascotPose::Bowing, new FirstReviewStep($review, true)->mascot());
    }

    public function testTheFirstRunKeepsTheBowingOctopusWhenARoundAfterTheApprovalIsSentBack(): void
    {
        $review = new Review([$this->round()->decidedAs(Decision::Approve), $this->round(2)->decidedAs(Decision::Changes)]);

        self::assertSame(MascotPose::Bowing, new FirstReviewStep($review, true)->mascot());
    }

    public function testTheFirstRunShowsTheBowingOctopusWhenARoundAfterASentBackOneIsApproved(): void
    {
        $review = new Review([$this->round()->decidedAs(Decision::Changes), $this->round(2)->decidedAs(Decision::Approve)]);

        self::assertSame(MascotPose::Bowing, new FirstReviewStep($review, true)->mascot());
    }

    public function testARoundThatEndedWithoutAVerdictNamesTheCodeReviewersVerdictStep(): void
    {
        $sentence = new FirstReviewStep(new Review([$this->round()->endedAs(new RoundEnding(RoundEnds::NoOutcomeInTime, 'no outcome in time'))]), true)->sentence();

        self::assertSame("The first review, of the change feat/thing of the alpha project, ended without a call of the Code reviewers' verdict step.", $sentence);
        self::assertNamesNoRemovedTeamName($sentence);
    }

    public function testADecidedFirstReviewSaysItIsCheckedWithItsOutcome(): void
    {
        $sentence = new FirstReviewStep(new Review([$this->round()->decidedAs(Decision::Approve)]), true)->sentence();

        self::assertSame('The first review, of the change feat/thing of the alpha project, is checked with the outcome approve.', $sentence);
        self::assertNamesNoRemovedTeamName($sentence);
    }

    private function round(int $number = 1): ReviewedRound
    {
        return new ReviewedRound(new RoundStart('round-'.$number, 'alpha', 2), new RoundPlace('feat/thing', $number), new DateTimeImmutable('2026-10-28T11:00:00+00:00'), null);
    }
}
