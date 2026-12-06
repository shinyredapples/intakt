<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Lanes\Domain\HeadLook;
use Intakt\Core\Lanes\Domain\LookedAtHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(ReviewAdmission::class)]
#[CoversClass(LookedAtHead::class)]
#[UsesClass(ReviewLaneHead::class)]
#[UsesClass(HeadLook::class)]
final class ReviewAdmissionTest extends TestCase
{
    private const string NOW = '2026-12-06 10:30:00';

    public function testAFinishedHeadIsTakenBeforeAnOlderPendingOne(): void
    {
        $admission = $this->admissionOf(
            $this->looked('old-pending', HeadLook::Pending, '2026-12-06 09:00:00'),
            $this->looked('finished', HeadLook::Finished),
        );

        self::assertSame(['finished', 'old-pending'], $this->changesOf($admission->inTakingOrder()));
    }

    public function testAHeadPendingForThirtyMinutesIsAdmitted(): void
    {
        $admission = $this->admissionOf($this->looked('pending', HeadLook::Pending, '2026-12-06 10:00:00'));

        self::assertSame(['pending'], $this->changesOf($admission->inTakingOrder()));
    }

    public function testAHeadPendingForLessThanThirtyMinutesIsNotAdmitted(): void
    {
        $admission = $this->admissionOf($this->looked('pending', HeadLook::Pending, '2026-12-06 10:00:01'));

        self::assertSame([], $admission->inTakingOrder());
    }

    public function testAHeadWithoutRunsOrAnUnreadHeadIsNeverAdmittedHoweverOld(): void
    {
        $admission = $this->admissionOf(
            $this->looked('no-runs', HeadLook::NoRuns, '2026-12-05 10:00:00'),
            $this->looked('unread', HeadLook::Unread, '2026-12-05 10:00:00'),
        );

        self::assertSame([], $admission->inTakingOrder());
    }

    public function testHeadsAdmittedByAgeGoOldestPendingFirst(): void
    {
        $admission = $this->admissionOf(
            $this->looked('younger', HeadLook::Pending, '2026-12-06 09:50:00'),
            $this->looked('older', HeadLook::Pending, '2026-12-06 09:40:00'),
        );

        self::assertSame(['older', 'younger'], $this->changesOf($admission->inTakingOrder()));
    }

    public function testTheChosenHeadsAreTheFirstOnesForTheFreeSlots(): void
    {
        $admission = $this->admissionOf(
            $this->looked('pending', HeadLook::Pending, '2026-12-06 09:00:00'),
            $this->looked('finished', HeadLook::Finished),
        );

        self::assertSame([['finished'], []], [$this->changesOf($admission->chosenFor(1)), $admission->chosenFor(0)]);
    }

    public function testEveryWaitingHeadApartFromTheKeptOnesLooksAgainButNoFinishedOne(): void
    {
        $kept = $this->looked('kept', HeadLook::Pending, '2026-12-06 09:00:00');
        $admission = $this->admissionOf(
            $kept,
            $this->looked('pending', HeadLook::Pending, '2026-12-06 10:29:00'),
            $this->looked('no-runs', HeadLook::NoRuns),
            $this->looked('unread', HeadLook::Unread),
            $this->looked('finished', HeadLook::Finished),
        );

        self::assertSame(['pending', 'no-runs', 'unread'], $this->changesOf($admission->waitingApartFrom([$kept->head])));
    }

    private function looked(string $change, HeadLook $look, ?string $pendingSince = null): LookedAtHead
    {
        $since = null === $pendingSince ? null : $this->at($pendingSince);

        return new LookedAtHead(new ReviewLaneHead(Uuid::v7(), 'alpha', $change, str_repeat('1', 40), $this->at('2026-12-06 09:00:00'), $since, null, 0, null), $look);
    }

    private function at(string $moment): DateTimeImmutable
    {
        $at = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $moment, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $at);

        return $at;
    }

    private function admissionOf(LookedAtHead ...$looked): ReviewAdmission
    {
        return new ReviewAdmission(array_values($looked), $this->at(self::NOW));
    }

    /**
     * @param list<ReviewLaneHead> $heads
     *
     * @return list<string>
     */
    private function changesOf(array $heads): array
    {
        return array_map(static fn (ReviewLaneHead $head): string => $head->change, $heads);
    }
}
