<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Domain;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\VerdictIdentity;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\ReviewSubject;
use Intakt\Core\Review\Domain\ReviewTarget;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Tests\Core\Review\SampleIdentity;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(RoundReviewer::class)]
#[UsesClass(ReviewRound::class)]
#[UsesClass(ReviewSubject::class)]
#[UsesClass(ReviewTarget::class)]
#[UsesClass(ChangeRound::class)]
#[UsesClass(VerdictIdentity::class)]
#[UsesClass(ReviewerState::class)]
#[UsesClass(ReviewerRole::class)]
#[UsesClass(ReviewerModel::class)]
#[UsesClass(PanelReviewer::class)]
final class RoundReviewerHoldTest extends TestCase
{
    public function testARunningReviewerIsHeldForOneHourFromItsStart(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);

        self::assertEquals(new DateTimeImmutable('2026-10-30 13:00:00Z'), $reviewer->heldUntil());
    }

    public function testARecoveryEndsTheHoldOfTheAttemptItsDeliveryTook(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 12:10:00Z'), $reviewer->heldUntil());
    }

    public function testAnAttemptStartedAfterARecoveryEndedTheHoldKeepsItsFullCeiling(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 13:05:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 14:05:00Z'), $reviewer->heldUntil());
    }

    public function testARecoveryOfTheDeliveryBehindAnEarlierAttemptLeavesTheHoldOfTheAttemptStartedSince(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 13:05:00Z'));

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 13:10:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 14:05:00Z'), $reviewer->heldUntil());
    }

    public function testAnAttemptStartedInTheSecondARecoveryEndedTheHoldKeepsItsFullCeiling(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 13:00:00Z'));

        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 13:00:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 14:00:00Z'), $reviewer->heldUntil());
    }

    public function testARecoveryOfTheDeliveryBehindAnAttemptStartedAgainInTheSameSecondLeavesTheNewAttemptsHold(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 13:00:00Z'), $reviewer->heldUntil());
    }

    public function testARecoveryEndsTheHoldOfTheAttemptItsDeliveryStartedOver(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $holder = $reviewer->holdingDelivery();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:02:00Z'));
        $reviewer->recordHolder($holder);

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 12:10:00Z'), $reviewer->heldUntil());
    }

    public function testAnAttemptStartedSinceTheDeliveryTookItNamesNoHoldingDelivery(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:02:00Z'));

        self::assertNull($reviewer->holdingDelivery());
    }

    public function testARecoveryEndsTheHoldOfItsAttemptEvenWhenTheClockSteppedBackBeforeTheEnd(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 11:59:59Z'));

        self::assertEquals(new DateTimeImmutable('2026-10-30 11:59:59Z'), $reviewer->heldUntil());
    }

    public function testAHoldARecoveryEndedHasEnded(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertTrue($reviewer->holdHasEnded());
    }

    public function testAHoldNoRecoveryEndedHasNotEnded(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');

        self::assertFalse($reviewer->holdHasEnded());
    }

    public function testTheHoldOfAnAttemptStartedAfterARecoveryEndedTheHoldBeforeHasNotEnded(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');
        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertFalse($reviewer->holdHasEnded());
    }

    public function testARunningReviewerIsHeldUntilItsHoldRunsOutAndNotAtThatMoment(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);

        self::assertTrue($reviewer->isHeldAt(new DateTimeImmutable('2026-10-30 12:59:59Z')));
        self::assertFalse($reviewer->isHeldAt(new DateTimeImmutable('2026-10-30 13:00:00Z')));
    }

    public function testAnEndedHoldHoldsNoReviewerEvenWhenTheClockStepsBackBeforeItsEnd(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);
        $reviewer->recordHolder('7');

        $reviewer->endHoldOf('7', new DateTimeImmutable('2026-10-30 12:10:00Z'));

        self::assertFalse($reviewer->isHeldAt(new DateTimeImmutable('2026-10-30 12:05:00Z')));
    }

    public function testAnUnfinishedReviewerAwaitsAWorkerWheneverNoneHoldsIt(): void
    {
        $reviewer = $this->reviewer();
        self::assertTrue($reviewer->awaitsAWorkerAt(new DateTimeImmutable('2026-10-30 12:00:00Z')));

        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Running->value);

        self::assertFalse($reviewer->awaitsAWorkerAt(new DateTimeImmutable('2026-10-30 12:59:59Z')));
        self::assertTrue($reviewer->awaitsAWorkerAt(new DateTimeImmutable('2026-10-30 13:00:00Z')));
    }

    public function testAFinishedReviewerAwaitsNoWorker(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->moveTo(ReviewerState::Verdict->value);

        self::assertFalse($reviewer->awaitsAWorkerAt(new DateTimeImmutable('2026-10-30 12:00:00Z')));
    }

    public function testAReviewerThatIsNotRunningIsNotHeld(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->recordStart(new DateTimeImmutable('2026-10-30 12:00:00Z'));
        $reviewer->moveTo(ReviewerState::Failed->value);

        self::assertNull($reviewer->heldUntil());
    }

    public function testARunningReviewerWithoutARecordedStartIsNotHeld(): void
    {
        $reviewer = $this->reviewer();
        $reviewer->moveTo(ReviewerState::Running->value);

        self::assertNull($reviewer->heldUntil());
    }

    private function reviewer(): RoundReviewer
    {
        $round = new ReviewRound(Uuid::v7(), new ReviewTarget(new ReviewSubject('alpha', __DIR__, 'Add the thing.', 'diff --git a/a b/a'), SampleIdentity::any()), new ChangeRound('feat/thing', 1, '[]'));
        $round->addReviewer(new UuidV7(), new PanelReviewer(new ReviewerRole('role', 'Look.'), new ReviewerModel(Tier::Standard, Provider::Anthropic), 1));

        return $round->reviewers()[0];
    }
}
