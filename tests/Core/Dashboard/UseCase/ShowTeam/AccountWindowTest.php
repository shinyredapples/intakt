<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\UseCase\ShowTeam;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Dashboard\UseCase\ShowTeam\AccountWindow;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(AccountWindow::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowUse::class)]
final class AccountWindowTest extends TestCase
{
    public function testEachWindowIsNamedInWords(): void
    {
        self::assertSame(
            ['Five-hour window', 'Weekly window'],
            array_map(static fn (UsageWindow $window): string => new AccountWindow($window, 0, 0)->inWords(), UsageWindow::cases()),
        );
    }

    public function testTheUsedShareIsRoundedToAWholePercent(): void
    {
        $window = AccountWindow::of(UsageWindow::Weekly, new WindowUse(new Usage(46.5, null), new DateTimeImmutable('2026-11-25T12:00:00Z'), 0));

        self::assertSame(47, $window->usedPercent);
    }

    public function testAReadingNotYetAMinuteOldWasMeasuredJustNow(): void
    {
        self::assertSame('46% used, measured just now', new AccountWindow(UsageWindow::FiveHour, 46, 59)->readingInWords());
    }

    public function testAReadingOfAMinuteUpToAnHourSaysItsMinutes(): void
    {
        self::assertSame(
            ['46% used, measured 1 min ago', '46% used, measured 59 min ago'],
            [new AccountWindow(UsageWindow::FiveHour, 46, 60)->readingInWords(), new AccountWindow(UsageWindow::FiveHour, 46, 3599)->readingInWords()],
        );
    }

    public function testAReadingOfAnHourUpToADaySaysItsHours(): void
    {
        self::assertSame(
            ['46% used, measured 1 h ago', '46% used, measured 23 h ago'],
            [new AccountWindow(UsageWindow::FiveHour, 46, 3600)->readingInWords(), new AccountWindow(UsageWindow::FiveHour, 46, 86399)->readingInWords()],
        );
    }

    public function testAReadingOfADayOrMoreSaysItsDays(): void
    {
        self::assertSame('61% used, measured 2 d ago', new AccountWindow(UsageWindow::Weekly, 61, 2 * 86400)->readingInWords());
    }

    public function testASpentWindowKeepsTheShareTheVendorReported(): void
    {
        self::assertSame('130% used, measured just now', new AccountWindow(UsageWindow::Weekly, 130, 0)->readingInWords());
    }
}
