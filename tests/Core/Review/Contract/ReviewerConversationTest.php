<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\ReviewerConversation;
use Intakt\Core\Review\Contract\ReviewLane;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\UuidV7;

#[CoversClass(ReviewerConversation::class)]
final class ReviewerConversationTest extends TestCase
{
    public function testARetryKeepsTheRoleTheRoundTheReviewerAndTheLaneUnderANewId(): void
    {
        $first = new ReviewerConversation('You review the docs.', new UuidV7(), new UuidV7(), new UuidV7(), lane: ReviewLane::Docs);
        $id = new UuidV7();

        $retry = $first->askedAgainAs($id);

        self::assertSame([$first->rolePrompt, $id, $first->round, $first->reviewerId, ReviewLane::Docs, true], [$retry->rolePrompt, $retry->id, $retry->round, $retry->reviewerId, $retry->lane, $retry->askedAgain]);
    }

    public function testARetryIsNotToldWhatTheFirstTryWasTold(): void
    {
        $first = new ReviewerConversation('You review for correctness.', new UuidV7())->toldToNameFindings()->toldToReadFirst();

        $retry = $first->askedAgainAs(new UuidV7());

        self::assertSame([false, false], [$retry->askedToNameFindings, $retry->askedToReadFirst]);
    }

    public function testARetryToldToReadFirstIsToldNothingElse(): void
    {
        $retry = new ReviewerConversation('You review for correctness.', new UuidV7())->askedAgainAs(new UuidV7())->toldToReadFirst();

        self::assertSame([true, false], [$retry->askedToReadFirst, $retry->askedToNameFindings]);
    }

    public function testARetryIsNotToldToCiteBecauseTheFirstTryWas(): void
    {
        $retry = new ReviewerConversation('You review for correctness.', new UuidV7())->toldToCite()->askedAgainAs(new UuidV7());

        self::assertFalse($retry->askedToCite);
    }

    public function testARetryToldToCiteIsToldNothingElse(): void
    {
        $retry = new ReviewerConversation('You review for correctness.', new UuidV7())->askedAgainAs(new UuidV7())->toldToCite();

        self::assertSame([true, false, false], [$retry->askedToCite, $retry->askedToReadFirst, $retry->askedToNameFindings]);
    }

    public function testARetryToldToNameFindingsIsToldNothingElse(): void
    {
        $retry = new ReviewerConversation('You review for correctness.', new UuidV7())->askedAgainAs(new UuidV7())->toldToNameFindings();

        self::assertSame([true, false], [$retry->askedToNameFindings, $retry->askedToReadFirst]);
    }
}
