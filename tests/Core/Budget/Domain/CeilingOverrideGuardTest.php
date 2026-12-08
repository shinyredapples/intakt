<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Domain;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\CeilingOverrides;
use Intakt\Core\Budget\Contract\StartDecision;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;

#[CoversClass(CeilingStartGuard::class)]
#[UsesClass(Account::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
final class CeilingOverrideGuardTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;

    public function testAnOverrideAboveTheConfiguredCeilingLetsTheAccountStart(): void
    {
        $this->read('main', 95.0);

        self::assertSame(StartDecision::AtCeiling, $this->guard(null)->decide($this->account('main'), 0));
        self::assertSame(StartDecision::Start, $this->guard(99.0, 'main', UsageWindow::FiveHour)->decide($this->account('main'), 0));
    }

    public function testAnOverrideBelowTheConfiguredCeilingHoldsTheAccountEarlier(): void
    {
        $this->read('main', 60.0);

        self::assertSame(StartDecision::AtCeiling, $this->guard(50.0, 'main', UsageWindow::FiveHour)->decide($this->account('main'), 0));
    }

    public function testAnOverrideOfAnotherAccountChangesNothing(): void
    {
        $this->read('team', 95.0);

        self::assertSame(StartDecision::AtCeiling, $this->guard(99.0, 'main', UsageWindow::FiveHour)->decide($this->account('team'), 0));
    }

    public function testAnOverrideOfAnotherWindowChangesNothing(): void
    {
        $this->read('main', 95.0);

        self::assertSame(StartDecision::AtCeiling, $this->guard(99.0, 'main', UsageWindow::Weekly)->decide($this->account('main'), 0));
    }

    public function testTheRoomOfAnAccountReadsTheOverrideToo(): void
    {
        $this->read('main', 95.0);

        self::assertNull($this->guard(99.0, 'main', UsageWindow::FiveHour)->roomOf($this->account('main'))->atCeiling);
        self::assertSame(UsageWindow::FiveHour, $this->guard(null)->roomOf($this->account('main'))->atCeiling);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock('2026-12-08 08:00:00 UTC');
        $this->readings = new ReadingsInMemory($this->clock);
    }

    private function guard(?float $percent, string $name = 'main', UsageWindow $window = UsageWindow::FiveHour): CeilingStartGuard
    {
        $overrides = $this->createStub(CeilingOverrides::class);
        $overrides->method('of')->willReturnCallback(static fn (Account $account, UsageWindow $asked): ?float => null !== $percent && $account->name === $name && $asked === $window ? $percent : null);

        return new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0], $overrides);
    }

    private function read(string $name, float $fiveHour): void
    {
        $this->readings->record(new WindowReading($this->account($name), UsageWindow::FiveHour, new Usage($fiveHour, $this->clock->now()->modify('+3 hours'))));
        $this->readings->record(new WindowReading($this->account($name), UsageWindow::Weekly, new Usage(10.0, $this->clock->now()->modify('+6 days'))));
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }
}
