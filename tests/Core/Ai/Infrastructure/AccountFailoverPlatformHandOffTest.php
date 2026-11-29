<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ai\Infrastructure;

use Closure;
use DateTimeImmutable;
use Generator;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\AccountCall;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountHandedOff;
use Intakt\Core\Budget\Infrastructure\AccountPicked;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadDefaults;
use Intakt\Tests\Core\Budget\HoldsInMemory;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Symfony\AI\Platform\Exception\AuthenticationException;
use Symfony\AI\Platform\Exception\ExceptionInterface;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\Stream\Delta\TextDelta;
use Symfony\AI\Platform\Result\StreamResult;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Clock\MockClock;

// Recorded readings rank the team account first, its weekly window resetting sooner than the default account's, so every call starts there and a limit on it moves the call to the default account ranked next.
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(TypedRejectionConverter::class)]
#[CoversClass(AccountCall::class)]
#[CoversClass(SendFailures::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountHandOff::class)]
#[UsesClass(Account::class)]
#[UsesClass(Usage::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(LedgerAccountPicks::class)]
#[UsesClass(AccountPicked::class)]
#[UsesClass(AccountHandedOff::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PayloadDefaults::class)]
#[UsesClass(AppendResult::class)]
final class AccountFailoverPlatformHandOffTest extends TestCase
{
    private MockClock $clock;
    private ReadingsInMemory $readings;
    private PicksInMemory $picks;

    public function testACallLimitedWhenTheFirstRankedAccountsAnswerIsReadAnswersFromTheSecondWithoutWaitingForTheReset(): void
    {
        $answer = $this->platform(new FailingWhenRead(new RateLimitExceededException(3600)), $this->answering('default'))->invoke('big', 'Review.');

        self::assertSame('default', $answer->asText());
        self::assertSame($this->account(Account::DEFAULT)->key(), $answer->getMetadata()->get(Account::METADATA));
    }

    public function testACallThatMovesForALimitReadFromTheAnswerAppendsOneHandOffNamingBothAccountsAndTheLimit(): void
    {
        $this->platform(new FailingWhenRead(new RateLimitExceededException(3600)), $this->answering('default'))->invoke('big', 'Review.')->asText();

        self::assertEquals([new AccountHandOff($this->account('team'), HandOffCause::Limit, $this->account(Account::DEFAULT), $this->clock->now())], $this->picks->handOffs);
    }

    public function testTheLedgerHoldsThePickOfTheFirstRankedAccountAndTheHandOffToTheSecond(): void
    {
        $ledger = new LedgerAccountPicks(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create()), StoredSerializerFactory::create(), new NullLogger());

        $this->platformRecordingTo($ledger, new FailingWhenRead(new RateLimitExceededException(3600)), $this->answering('default'))->invoke('big', 'Review.')->asText();

        self::assertEquals($this->account('team'), $ledger->latestOf(Provider::ClaudeCode)?->picked);
        self::assertEquals(new AccountHandOff($this->account('team'), HandOffCause::Limit, $this->account(Account::DEFAULT), $this->clock->now()), $ledger->latestHandOffOf(Provider::ClaudeCode));
    }

    public function testACallLimitedAsItIsSentToItsPickedAccountRecordsAHandOffToTheAccountThatAnswered(): void
    {
        $this->platform($this->answering(static fn (): never => throw new RateLimitExceededException(3600)), $this->answering('default'))->invoke('big', 'Review.')->asText();

        self::assertEquals([new AccountHandOff($this->account('team'), HandOffCause::Limit, $this->account(Account::DEFAULT), $this->clock->now())], $this->picks->handOffs);
    }

    public function testACallAnsweredByItsPickedAccountRecordsNoHandOff(): void
    {
        $this->platform($this->answering('team'), $this->answering('default'))->invoke('big', 'Review.')->asText();

        self::assertSame([], $this->picks->handOffs);
    }

    public function testACallThatLeftItsPickedAccountForARejectedKeyRecordsNoLimitHandOff(): void
    {
        $answer = $this->platform($this->answering(static fn (): never => throw new AuthenticationException('revoked')), $this->answering('default'))->invoke('big', 'Review.');

        self::assertSame('default', $answer->asText());
        self::assertSame([], $this->picks->handOffs);
    }

    public function testTheContinuingAccountsTokenUsageIsCountedOnce(): void
    {
        $answering = $this->answering(static function (): TextResult {
            $answer = new TextResult('default');
            $answer->getMetadata()->add('token_usage', new TokenUsage(
                promptTokens: 100,
                completionTokens: 20,
                totalTokens: 120,
            ));

            return $answer;
        });

        $answer = $this->platform(new FailingWhenRead(new RateLimitExceededException(3600)), $answering)->invoke('big', 'Review.');
        $answer->asText();
        $usage = $answer->getMetadata()->get('token_usage');

        self::assertInstanceOf(TokenUsage::class, $usage);
        self::assertSame(120, $usage->getTotalTokens());
    }

    public function testACallLimitedOnEveryAccountOfItsProviderGivesTheCallerTheLimitAfterTryingEachOnce(): void
    {
        $team = new FailingWhenRead(new RateLimitExceededException(3600));
        $default = new FailingWhenRead(new RateLimitExceededException(600));

        try {
            $this->platform($team, $default)->invoke('big', 'Review.')->asText();
            self::fail('A call limited on every account answered.');
        } catch (RateLimitExceededException $limit) {
            self::assertSame(600, $limit->getRetryAfter());
        }

        self::assertSame([1, 1], [$team->calls, $default->calls]);
        self::assertSame([], $this->picks->handOffs);
    }

    public function testAStreamCutOffAfterItsFirstChunkIsNotContinuedOnAnotherAccount(): void
    {
        $cut = $this->answering(static fn (): StreamResult => new StreamResult((static function (): Generator {
            yield new TextDelta('Half an answer');

            throw new RateLimitExceededException(3600);
        })()));
        $default = new FailingWhenRead(new RuntimeException('never sent'));

        try {
            iterator_to_array($this->platform($cut, $default)->invoke('big', 'Review.')->asStream());
            self::fail('A cut stream was read whole.');
        } catch (ExceptionInterface) {
        }

        self::assertSame(0, $default->calls);
        self::assertSame([], $this->picks->handOffs);
    }

    protected function setUp(): void
    {
        $this->clock = new MockClock(new DateTimeImmutable('2026-11-28T12:00:00+00:00'));
        $this->readings = new ReadingsInMemory($this->clock);
        $this->picks = new PicksInMemory();
        $this->readings->record(new WindowReading($this->account(Account::DEFAULT), UsageWindow::Weekly, new Usage(60.0, $this->clock->now()->modify('+2 days'))));
        $this->readings->record(new WindowReading($this->account('team'), UsageWindow::Weekly, new Usage(60.0, $this->clock->now()->modify('+3 hours'))));
    }

    private function answering(string|Closure $answer): PlatformInterface
    {
        return MockPlatformFactory::createPlatform($answer);
    }

    private function platform(PlatformInterface $team, PlatformInterface $default): AccountFailoverPlatform
    {
        return $this->platformRecordingTo($this->picks, $team, $default);
    }

    private function platformRecordingTo(AccountPicks $picks, PlatformInterface $team, PlatformInterface $default): AccountFailoverPlatform
    {
        $ranking = new MeasuredRoomRanking(new HoldsInMemory($this->clock), new CeilingStartGuard($this->readings, $this->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $picks, $this->clock);

        return new AccountFailoverPlatform(Provider::ClaudeCode, [Account::DEFAULT => $default, 'team' => $team], new NoCooldowns(), $this->clock, new NullLogger(), new NoPinnedProviderCooldowns(), $ranking, $picks);
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }
}
