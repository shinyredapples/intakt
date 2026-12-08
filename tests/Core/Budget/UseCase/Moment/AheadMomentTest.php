<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Moment;

use Intakt\Core\Budget\UseCase\Moment\AheadMoment;
use Intakt\Core\Budget\UseCase\Moment\MomentNotAccepted;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(AheadMoment::class)]
#[CoversClass(MomentNotAccepted::class)]
final class AheadMomentTest extends TestCase
{
    public function testAMomentAheadIsReadAsUtc(): void
    {
        $moment = $this->moments()->parse('2026-12-24T18:00');

        self::assertSame('2026-12-24T18:00:00+00:00', $moment->format('c'));
    }

    public function testAMomentRightNowIsNotAhead(): void
    {
        $this->expectException(MomentNotAccepted::class);

        $this->moments()->parse('2026-12-08T10:00:00');
    }

    #[DataProvider('unreadable')]
    public function testTextThatIsNoMomentIsRefused(string $text): void
    {
        $this->expectException(MomentNotAccepted::class);

        $this->moments()->parse($text);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadable(): iterable
    {
        yield 'words' => ['tomorrow'];
        yield 'a day that does not exist' => ['2027-06-31T10:00'];
        yield 'an hour that does not exist' => ['2027-06-30T25:00'];
    }

    private function moments(): AheadMoment
    {
        return new AheadMoment(new MockClock('2026-12-08 10:00:00 UTC'));
    }
}
