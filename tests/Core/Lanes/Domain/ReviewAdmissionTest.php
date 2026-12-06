<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Lanes\Domain\ReadHead;
use Intakt\Core\Lanes\Domain\ReviewAdmission;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewAdmission::class)]
#[CoversClass(ReadHead::class)]
#[CoversClass(ReviewLaneHead::class)]
final class ReviewAdmissionTest extends TestCase
{
    private const string NOW = '2026-12-06T10:30:00+00:00';

    public function testAHeadWithFinishedCiIsTakenBeforeAnOlderPendingOne(): void
    {
        $pending = ReadHead::pending($this->head('1', '2026-12-06T10:29:00+00:00'), $this->now());
        $finished = ReadHead::finished($this->head('2'));

        self::assertSame($finished, new ReviewAdmission()->next([$pending, $finished], $this->now()));
    }

    public function testAHeadWithFinishedCiIsTakenBeforeAHeadPendingPastTheAgeThatComesFirstInTheQueue(): void
    {
        $aged = ReadHead::pending($this->head('1', '2026-12-06T09:00:00+00:00'), $this->now());
        $finished = ReadHead::finished($this->head('2'));

        self::assertSame($finished, new ReviewAdmission()->next([$aged, $finished], $this->now()));
    }

    public function testAHeadPendingForThirtyMinutesIsAdmittedByAge(): void
    {
        $aged = ReadHead::pending($this->head('1', '2026-12-06T10:00:00+00:00'), $this->now());

        self::assertSame($aged, new ReviewAdmission()->next([$aged], $this->now()));
    }

    public function testAHeadPendingForJustUnderThirtyMinutesIsNotAdmitted(): void
    {
        $young = ReadHead::pending($this->head('1', '2026-12-06T10:00:01+00:00'), $this->now());

        self::assertNull(new ReviewAdmission()->next([$young], $this->now()));
    }

    public function testOfTwoHeadsPastTheAgeTheOneLongestPendingGoesFirst(): void
    {
        $younger = ReadHead::pending($this->head('1', '2026-12-06T09:50:00+00:00'), $this->now());
        $older = ReadHead::pending($this->head('2', '2026-12-06T09:40:00+00:00'), $this->now());

        self::assertSame($older, new ReviewAdmission()->next([$younger, $older], $this->now()));
    }

    public function testAHeadFirstReadPendingNowStartsItsWaitNow(): void
    {
        $read = ReadHead::pending($this->head('1'), $this->now());

        self::assertEquals($this->now(), $read->pendingSince);
        self::assertNull(new ReviewAdmission()->next([$read], $this->now()));
    }

    private function head(string $change, ?string $pendingSince = null): ReviewLaneHead
    {
        return new ReviewLaneHead('alpha', $change, str_repeat('a', 40), new DateTimeImmutable('2026-12-06T08:00:00+00:00'), null === $pendingSince ? null : $this->moment($pendingSince));
    }

    private function now(): DateTimeImmutable
    {
        return $this->moment(self::NOW);
    }

    private function moment(string $atom): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $atom, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);

        return $moment;
    }
}
