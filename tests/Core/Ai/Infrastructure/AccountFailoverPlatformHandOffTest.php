<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\AccountCooldowns;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\LimitHandOffs;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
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
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\DeferredResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Throwable;

#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(TypedRejectionConverter::class)]
#[CoversClass(LimitHandOffs::class)]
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
#[UsesClass(AccountCooldownWindows::class)]
final class AccountFailoverPlatformHandOffTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private PicksInMemory $picks;

    public function testACallLimitedAsItIsSentOnTheFirstAccountAnswersFromTheNextRankedAccount(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedAsSent(), 'team' => MockPlatformFactory::createPlatform('from team')]);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
    }

    // The reviewers' probe, because an HTTP provider reports its 429 when the answer is read, not when the call is sent.
    public function testACallLimitedWhenItsAnswerIsReadAnswersFromTheNextRankedAccountWithoutWaitingForTheReset(): void
    {
        $platform = $this->platform([Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(3600)), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $answer = $platform->invoke('big', 'Review.');

        self::assertSame('from team', $answer->asText());
        self::assertSame('claude_code.team', $answer->getMetadata()->get(Account::METADATA));
    }

    public function testAHandOffIsRecordedNamingTheAccountLeftTheLimitAndTheAccountThatTookTheCall(): void
    {
        $platform = $this->platform([Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(3600)), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $platform->invoke('big', 'Review.')->getResult();

        self::assertSame(Account::DEFAULT, $this->picks->recorded[0]->picked?->name);
        self::assertEquals([new AccountHandOff(Provider::ClaudeCode, $this->account(Account::DEFAULT), AccountHandOff::CAUSE_LIMIT, $this->account('team'), $this->clock->now())], $this->picks->handOffs);
    }

    public function testALimitRaisedByALaterConversionStepOfTheAnswerIsHandedOffAndRecorded(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedByALaterStep(), 'team' => MockPlatformFactory::createPlatform('from team')]);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
        self::assertCount(1, $this->picks->handOffs);
    }

    public function testAHandOffIsRecordedOnlyOnceAnAnswerIsRead(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedAsSent(), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $answer = $platform->invoke('big', 'Review.');

        self::assertSame([], $this->picks->handOffs);
        $answer->getResult();
        self::assertCount(1, $this->picks->handOffs);
    }

    public function testACallAnsweredByTheAccountThePickNamedRecordsNoHandOff(): void
    {
        $platform = $this->platform([Account::DEFAULT => MockPlatformFactory::createPlatform('from default'), 'team' => MockPlatformFactory::createPlatform('from team')]);

        $platform->invoke('big', 'Review.')->getResult();

        self::assertSame([], $this->picks->handOffs);
    }

    // The reviewers' probe: no account answered, so no account took the call.
    public function testACallWhoseNextAccountIsLimitedWhenReadRecordsNoHandOffAndEndsWithTheLimit(): void
    {
        $platform = $this->platform([Account::DEFAULT => $this->limitedAsSent(), 'team' => new FailingWhenRead(new RateLimitExceededException(3600))]);
        $answer = $platform->invoke('big', 'Review.');

        try {
            $answer->getResult();
            self::fail('Neither account answered, yet the answer was read.');
        } catch (RateLimitExceededException) {
        }

        self::assertSame([], $this->picks->handOffs);
    }

    public function testACallLimitedOnEveryAccountOfItsProviderEndsWithTheProvidersWaitAndRecordsNoHandOff(): void
    {
        $clock = new NativeClock();
        $cooldowns = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, new InMemoryLedger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::ClaudeCode->value => [Account::DEFAULT, 'team']]);
        $platform = $this->platformOn([Account::DEFAULT => new FailingWhenRead(new RateLimitExceededException(3600)), 'team' => $this->limitedAsSent()], $cooldowns, $clock);
        $answer = $platform->invoke('big', 'Review.');

        try {
            $answer->getResult();
            self::fail('Every account is limited, yet the answer was read.');
        } catch (Throwable $wait) {
            self::assertInstanceOf(EveryAccountCoolingDown::class, $wait);
            self::assertEqualsWithDelta(3600, $wait->secondsUntilAnAccountIsFree, 2);
            self::assertSame('Every account of provider "claude_code" is cooling down.', $wait->getMessage());
        }

        self::assertSame([], $this->picks->handOffs);
    }

    // The reviewers' probe: the account the pick named is skipped for a wait another worker stored after the ranking, which can be a rejection or an error cooldown, so it is no limit hand-off.
    public function testAPickedAccountSkippedForAWaitStoredAfterTheRankingRecordsNoLimitHandOff(): void
    {
        $reads = 0;
        $cooldowns = self::createStub(AccountCooldowns::class);
        $cooldowns->method('secondsUntilFree')->willReturnCallback(static function (Account $account) use (&$reads): int {
            return Account::DEFAULT === $account->name && 2 <= ++$reads ? 60 : 0;
        });
        $cooldowns->method('isRejected')->willReturnCallback(static fn (Account $account): bool => Account::DEFAULT === $account->name && 2 <= $reads);
        $platform = $this->platformOn([Account::DEFAULT => MockPlatformFactory::createPlatform('from default'), 'team' => MockPlatformFactory::createPlatform('from team')], $cooldowns, $this->clock);

        self::assertSame('from team', $platform->invoke('big', 'Review.')->asText());
        self::assertSame([], $this->picks->handOffs);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
        $this->readings->record(new WindowReading($this->account(Account::DEFAULT), UsageWindow::Weekly, new Usage(10.0, $this->clock->now()->modify('+2 days'))));
        $this->readings->record(new WindowReading($this->account('team'), UsageWindow::Weekly, new Usage(40.0, $this->clock->now()->modify('+2 days'))));
    }

    private function limitedAsSent(): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willThrowException(new RateLimitExceededException(3600));

        return $platform;
    }

    private function limitedByALaterStep(): PlatformInterface
    {
        $platform = self::createStub(PlatformInterface::class);
        $platform->method('invoke')->willReturnCallback(static function (): DeferredResult {
            $answer = MockPlatformFactory::createPlatform('never read')->invoke('big', 'Review.');
            $answer->onConvert(static fn (): never => throw new RateLimitExceededException(3600));

            return $answer;
        });

        return $platform;
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platform(array $platforms): AccountFailoverPlatform
    {
        return $this->platformOn($platforms, new NoCooldowns(), $this->clock);
    }

    /**
     * @param non-empty-array<string, PlatformInterface> $platforms
     */
    private function platformOn(array $platforms, AccountCooldowns $cooldowns, ClockInterface $clock): AccountFailoverPlatform
    {
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $this->picks, $this->clock);

        return new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking);
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }
}
