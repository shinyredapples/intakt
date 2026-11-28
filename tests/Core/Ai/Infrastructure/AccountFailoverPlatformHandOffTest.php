<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Throwable;

// Recorded readings rank the accounts, a scripted limit cuts the first call off, and the ledger double shows the pick and the hand-off.
#[CoversClass(AccountFailoverPlatform::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountHandOff::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
final class AccountFailoverPlatformHandOffTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private PicksInMemory $picks;

    public function testACallLimitedOnTheFirstAccountAnswersFromTheNextRankedAccountWithoutWaitingForTheReset(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limited(3600), 'team' => MockPlatformFactory::createPlatform('from team')]);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
    }

    public function testAHandOffIsRecordedNamingTheAccountLeftTheLimitAndTheAccountThatTookTheCall(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limited(3600), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $platform->invoke('big', 'Review.');

        self::assertEquals([new AccountHandOff(Provider::ClaudeCode, $this->account(Account::DEFAULT), AccountHandOff::CAUSE_LIMIT, $this->account('team'), $this->clock->now())], $this->picks->handOffs);
        self::assertSame(Account::DEFAULT, $this->picks->recorded[0]->picked?->name);
    }

    public function testACallAnsweredByTheAccountThePickNamedRecordsNoHandOff(): void
    {
        $platform = $this->platform([Account::DEFAULT => MockPlatformFactory::createPlatform('from default'), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $platform->invoke('big', 'Review.');

        self::assertSame([], $this->picks->handOffs);
    }

    public function testACallLimitedOnEveryAccountRecordsNoHandOffAndKeepsTheWait(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limited(3600), 'team' => $this->limited(3600)]);

        $failure = null;
        try {
            $platform->invoke('big', 'Review.');
        } catch (Throwable $failure) {
        }

        self::assertNotNull($failure);
        self::assertSame([], $this->picks->handOffs);
    }

    public function testACallNeverMovesToAnotherProviderWhenEveryAccountOfItsProviderIsLimited(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limited(3600), 'team' => $this->limited(3600)]);

        try {
            $platform->invoke('big', 'Review.');
        } catch (Throwable) {
        }

        self::assertSame([], $this->picks->handOffs);
        self::assertSame([Provider::ClaudeCode], array_values(array_unique(array_map(static fn (AccountPick $pick): Provider => $pick->provider, $this->picks->recorded))));
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
        $this->readings->record(new WindowReading($this->account(Account::DEFAULT), UsageWindow::Weekly, new Usage(10.0, $this->clock->now()->modify('+2 days'))));
        $this->readings->record(new WindowReading($this->account('team'), UsageWindow::Weekly, new Usage(40.0, $this->clock->now()->modify('+2 days'))));
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platform(array $platforms): AccountFailoverPlatform
    {
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);

        return new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, new NoCooldowns(), $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
    }

    private function limited(int $resetInSeconds): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException(new RateLimitExceededException($resetInSeconds));

        return $platform;
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }
}
