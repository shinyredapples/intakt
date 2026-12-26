<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WeeklyBuildShares;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\WeeklyRoomForecast;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Core\Budget\Infrastructure\DoctrineWeeklyBuildShares;
use Intakt\Core\Budget\Infrastructure\MeasuredExpiringRoom;
use Intakt\Core\Lanes\Contract\ExpiringRoom;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\ClockInterface;

// Through the lane's contract on the container, so the wiring is proved with every sum.
#[Group('persistence')]
#[CoversClass(MeasuredExpiringRoom::class)]
#[UsesClass(DoctrineMeasuredUse::class)]
#[UsesClass(DoctrineWeeklyBuildShares::class)]
#[UsesClass(WeeklyRoomForecast::class)]
#[UsesClass(Account::class)]
#[UsesClass(PinnableClock::class)]
final class MeasuredExpiringRoomTest extends KernelTestCase
{
    private PinnableClock $clock;

    public function testTheRoomsOfTwoAccountsAreSummedEachInItsOwnTypicalBuilds(): void
    {
        $this->useUpAnHour($this->claude('main'), '2026-11-01T10:30:00Z');
        $this->useUpAnHour($this->claude('spare'), '2026-11-01T12:00:00Z');
        $this->recordBuilds($this->claude('main'), 0.05, 0.1, 0.4);
        $this->recordBuilds($this->claude('spare'), 0.125);

        // Two terms, because main has 65% of its week left in builds of 10% and spare 50% in builds of 12.5%.
        self::assertEqualsWithDelta(6.5 + 4.0, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountWithoutAMeasuredRateAddsNothing(): void
    {
        $this->measureMain();
        $this->read($this->claude('spare'), 20.0, '2026-11-01T12:00:00Z');
        $this->recordBuilds($this->claude('spare'), 0.125);

        self::assertEqualsWithDelta(6.5, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountWithoutRecordedBuildsAddsNothingAndTakesNoOtherAccountsMedian(): void
    {
        $this->measureMain();
        $this->useUpAnHour($this->claude('spare'), '2026-11-01T12:00:00Z');

        self::assertEqualsWithDelta(6.5, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountWhoseLatestReadingIsNoLongerTrustedAddsNothing(): void
    {
        $this->useUpAnHour($this->claude('spare'), '2026-11-01T12:00:00Z');
        $this->recordBuilds($this->claude('spare'), 0.125);
        $this->read($this->claude('main'), 10.0, '2026-11-01T10:15:01Z');
        $this->clock->sleep(1801);
        $this->read($this->claude('main'), 20.0, '2026-11-01T10:15:01Z');
        $this->recordBuilds($this->claude('main'), 0.2);

        // Not a round number, because main uses 10 points every 1801 seconds and its reset is 2700 seconds after its latest reading of 20%.
        self::assertEqualsWithDelta((80.0 - 27000 / 1801) / 100 / 0.2, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountThatIsNotEnabledAddsNothing(): void
    {
        $this->measureMain();
        $this->useUpAnHour($this->claude('retired'), '2026-11-01T12:00:00Z');
        $this->recordBuilds($this->claude('retired'), 0.125);

        self::assertEqualsWithDelta(6.5, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountOfAProviderNoBuildRunsOnAddsNothing(): void
    {
        $codex = new Account(Provider::Codex, 'main');
        $this->measureMain();
        $this->useUpAnHour($codex, '2026-11-01T12:00:00Z');
        $this->recordBuilds($codex, 0.125);

        self::assertEqualsWithDelta(6.5, $this->typicalBuilds(), 1e-9);
    }

    public function testAnAccountWhoseMedianBuildUsedNothingAddsNothing(): void
    {
        $this->measureMain();
        $this->useUpAnHour($this->claude('spare'), '2026-11-01T12:00:00Z');
        $this->recordBuilds($this->claude('spare'), 0.0);

        self::assertEqualsWithDelta(6.5, $this->typicalBuilds(), 1e-9);
    }

    public function testAMeasuredWeekWithNothingLeftIsARoomOfZeroAndNotAnUnknownOne(): void
    {
        $this->useUpAnHour($this->claude('main'), '2026-11-01T20:00:00Z');
        $this->recordBuilds($this->claude('main'), 0.1);

        self::assertSame(0.0, $this->typicalBuilds());
    }

    public function testTheRoomIsUnknownWhenNoAccountHasBothARateAndRecordedBuilds(): void
    {
        $this->useUpAnHour($this->claude('main'), '2026-11-01T10:30:00Z');
        $this->recordBuilds($this->claude('spare'), 0.125);

        self::assertNull($this->typicalBuilds());
    }

    public function testTheRoomIsUnknownOnAnInstallThatMeasuredNothing(): void
    {
        self::assertNull($this->typicalBuilds());
    }

    public function testARoomKnownBeforeIsUnknownOnceItsReadingIsNoLongerTrusted(): void
    {
        $this->measureMain();
        $this->clock->sleep(1800);
        $atTheLimit = $this->typicalBuilds();
        $this->clock->sleep(1);

        self::assertNotNull($atTheLimit);
        self::assertNull($this->typicalBuilds());
    }

    protected function setUp(): void
    {
        $container = self::getContainer();
        EmptyDatabase::rowsIn($container);
        $accounts = self::createStub(EnabledAccounts::class);
        $accounts->method('of')->willReturnCallback(fn (Provider $provider): array => match ($provider) {
            Provider::ClaudeCode => [$this->claude('main'), $this->claude('spare')],
            Provider::Codex => [new Account(Provider::Codex, 'main')],
            default => [],
        });
        $container->set(EnabledAccounts::class, $accounts);
        $clock = $container->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);
        $this->clock = $clock;
        $this->clock->pinAt('2026-11-01 09:00:00 UTC');
    }

    private function claude(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    // Always 6.5 typical builds, so a test sees any room another account adds to it.
    private function measureMain(): void
    {
        $this->useUpAnHour($this->claude('main'), '2026-11-01T10:30:00Z');
        $this->recordBuilds($this->claude('main'), 0.1);
    }

    // Pins the clock back to 08:00 first, because every account is read in the same hour, whatever order a test measures them in.
    private function useUpAnHour(Account $account, string $resetsAt): void
    {
        $this->clock->pinAt('2026-11-01 08:00:00 UTC');
        $this->read($account, 10.0, $resetsAt);
        $this->clock->sleep(3600);
        $this->read($account, 20.0, $resetsAt);
    }

    private function read(Account $account, float $usedPercent, string $resetsAt): void
    {
        $measured = self::getContainer()->get(MeasuredUse::class);
        self::assertInstanceOf(MeasuredUse::class, $measured);
        $reset = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $resetsAt, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $reset);

        self::assertSame(ReadingOutcome::Recorded, $measured->record(new WindowReading($account, UsageWindow::Weekly, new Usage($usedPercent, $reset))));
    }

    private function recordBuilds(Account $account, float ...$shares): void
    {
        $recorded = self::getContainer()->get(WeeklyBuildShares::class);
        self::assertInstanceOf(WeeklyBuildShares::class, $recorded);

        foreach ($shares as $share) {
            $recorded->record($account, $share);
        }
    }

    private function typicalBuilds(): ?float
    {
        $room = self::getContainer()->get(ExpiringRoom::class);
        self::assertInstanceOf(ExpiringRoom::class, $room);

        return $room->typicalBuilds();
    }
}
