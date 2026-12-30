<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\Forge\Contract;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Plugin\Forge\Contract\NewestOwnerDecision;
use Intakt\Plugin\Forge\Contract\OwnerDecisionKind;
use Intakt\Plugin\Forge\Contract\OwnerHeadDecision;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(NewestOwnerDecision::class)]
#[UsesClass(OwnerHeadDecision::class)]
final class NewestOwnerDecisionTest extends TestCase
{
    #[DataProvider('readsAfterARecordedDecision')]
    public function testOnlyARecordedApprovalTheForgeNoLongerShowsIsVoidUpToItsTime(NewestOwnerDecision $read, ?OwnerHeadDecision $recorded, ?string $voidedUntil): void
    {
        self::assertSame($voidedUntil, $read->comparedWith($recorded)->approvalsVoidedUntil?->format('H:i'));
    }

    /**
     * @return iterable<string, array{NewestOwnerDecision, ?OwnerHeadDecision, ?string}>
     */
    public static function readsAfterARecordedDecision(): iterable
    {
        $approval = new OwnerHeadDecision(OwnerDecisionKind::Approval, self::at('09:00'));

        yield 'the approval is gone' => [new NewestOwnerDecision(null, null, []), $approval, '09:00'];
        yield 'only another approval is left' => [new NewestOwnerDecision(null, null, [self::at('08:00')]), $approval, '09:00'];
        yield 'the approval is still shown' => [new NewestOwnerDecision(null, null, [self::at('08:00'), self::at('09:00')]), $approval, null];
        $byReview = static fn (?string $review): OwnerHeadDecision => new OwnerHeadDecision(OwnerDecisionKind::Approval, self::at('09:00'), '', $review);
        yield 'its review lost its commit' => [new NewestOwnerDecision(null, null, [], [$byReview('7')]), $byReview('7'), null];
        yield 'a comment, and a review of its second lost its commit' => [new NewestOwnerDecision(null, null, [], [$byReview('7')]), $approval, '09:00'];
        yield 'a review, and another one of its second lost its commit' => [new NewestOwnerDecision(null, null, [], [$byReview('8')]), $byReview('7'), '09:00'];
        yield 'the forge was not asked for approvals' => [new NewestOwnerDecision(null), $approval, null];
        yield 'nothing was recorded' => [new NewestOwnerDecision(null, null, []), null, null];
        yield 'a send-back was recorded, which no missing comment takes back' => [new NewestOwnerDecision(null, null, []), new OwnerHeadDecision(OwnerDecisionKind::Changes, self::at('09:00')), null];
        yield 'an older review was dismissed too' => [new NewestOwnerDecision(null, self::at('08:00'), []), $approval, '09:00'];
        yield 'a newer review was dismissed too' => [new NewestOwnerDecision(null, self::at('10:00'), []), $approval, '10:00'];
    }

    private static function at(string $time): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, '2026-11-25T'.$time.':00+00:00', new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }
}
