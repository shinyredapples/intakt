<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use InvalidArgumentException;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Infrastructure\AccountHandedOff;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadDefaults;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use Intakt\Tests\Support\Log\LogRecords;
use Intakt\Tests\Support\Log\RecordingLogger;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

#[CoversClass(LedgerAccountPicks::class)]
#[CoversClass(AccountHandedOff::class)]
#[CoversClass(AccountHandOff::class)]
#[UsesClass(Account::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PayloadDefaults::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(AppendResult::class)]
final class LedgerAccountHandOffsTest extends TestCase
{
    use AssertsLoggedErrors;

    private const string AT = '2026-11-28T12:30:00+00:00';

    public function testARecordedHandOffReadsBackWithTheAccountLeftItsCauseAndTheAccountThatTookTheCall(): void
    {
        $handOffs = $this->handOffs(new InMemoryLedger());
        $handOff = new AccountHandOff($this->account('default'), HandOffCause::Limit, $this->account('team'), $this->at());

        $handOffs->recordHandOff($handOff);

        self::assertEquals($handOff, $handOffs->latestHandOffOf(Provider::ClaudeCode));
    }

    public function testAHandOffToAnotherProvidersAccountReadsBackWithThatProvider(): void
    {
        $handOffs = $this->handOffs(new InMemoryLedger());

        $handOffs->recordHandOff(new AccountHandOff($this->account('default'), HandOffCause::Limit, new Account(Provider::Codex, 'default'), $this->at()));

        self::assertSame(Provider::Codex, $handOffs->latestHandOffOf(Provider::ClaudeCode)?->took->provider);
    }

    public function testTheHandOffIsStoredAsTheProviderOfTheAccountLeftWithUtcMoments(): void
    {
        $ledger = new InMemoryLedger();

        $this->handOffs($ledger)->recordHandOff(new AccountHandOff($this->account('default'), HandOffCause::KeyRejected, $this->account('team'), new DateTimeImmutable('2026-11-28T14:30:00+02:00')));

        $stored = $ledger->newestOfKindAbout(LedgerEventKind::AccountHandedOff, 'claude_code');
        self::assertInstanceOf(RecordedEvent::class, $stored);
        self::assertSame('{"left_provider":"claude_code","left":"default","cause":"key-rejected","took_provider":"claude_code","took":"team","at":"2026-11-28T12:30:00+00:00"}', $stored->event->payload);
    }

    public function testTheLatestHandOffOfAProviderIsItsNewestOne(): void
    {
        $handOffs = $this->handOffs(new InMemoryLedger());
        $handOffs->recordHandOff(new AccountHandOff($this->account('default'), HandOffCause::Limit, $this->account('team'), $this->at()));
        $handOffs->recordHandOff(new AccountHandOff($this->account('team'), HandOffCause::TemporaryFailure, $this->account('default'), $this->at()));

        self::assertSame(HandOffCause::TemporaryFailure, $handOffs->latestHandOffOf(Provider::ClaudeCode)?->cause);
    }

    public function testAHandOffAwayFromAnotherProviderIsNotRead(): void
    {
        $handOffs = $this->handOffs(new InMemoryLedger());
        $handOffs->recordHandOff(new AccountHandOff(new Account(Provider::Codex, 'default'), HandOffCause::Limit, $this->account('team'), $this->at()));

        self::assertNull($handOffs->latestHandOffOf(Provider::ClaudeCode));
    }

    public function testAProviderWithoutAHandOffReadsAsNone(): void
    {
        self::assertNull($this->handOffs(new InMemoryLedger())->latestHandOffOf(Provider::ClaudeCode));
    }

    public function testTheLatestHandOffIsOneNewestHandOffRowAndNeverTheProvidersHistory(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('newestOfKindAbout')->with(LedgerEventKind::AccountHandedOff, 'claude_code')->willReturn($this->stored(self::row()));
        $ledger->expects(self::never())->method('readOfKindAbout');

        self::assertSame('team', $this->handOffs($ledger)->latestHandOffOf(Provider::ClaudeCode)?->took->name);
    }

    public function testAFailedAppendOfAHandOffIsLoggedAndNotThrown(): void
    {
        $this->handOffs(new InMemoryLedger(0))->recordHandOff(new AccountHandOff($this->account('default'), HandOffCause::Limit, $this->account('team'), $this->at()));

        self::assertLoggedError('error', 'An account hand-off from claude_code.default was not recorded.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rowsThatDoNotFit(): iterable
    {
        yield 'another provider in the payload' => [self::row(['left_provider' => 'codex'])];
        yield 'an account left the configuration refuses' => [self::row(['left' => 'Default'])];
        yield 'an unknown cause' => [self::row(['cause' => 'tired'])];
        yield 'a taking account of an unknown provider' => [self::row(['took_provider' => 'nobody'])];
        yield 'a taking account the configuration refuses' => [self::row(['took' => 'Team'])];
        yield 'a moment on February 30' => [self::row(['at' => '2026-02-30T12:30:00+00:00'])];
        yield 'a moment with an offset written +0000' => [self::row(['at' => '2026-11-28T12:30:00+0000'])];
        yield 'a moment that ends in a NUL byte' => [self::row(['at' => self::AT."\0"])];
        yield 'a missing account that took the call' => [self::row(['took' => null])];
        yield 'the same account left and taking the call' => [self::row(['took' => 'default'])];
        yield 'no JSON' => ['{"left_provider":'];
    }

    #[DataProvider('rowsThatDoNotFit')]
    public function testAStoredHandOffThatDoesNotFitReadsAsNoHandOff(string $payload): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($this->stored($payload));

        self::assertNull($this->handOffs($ledger)->latestHandOffOf(Provider::ClaudeCode));
    }

    public function testAHandOffNamingTheSameAccountTwiceIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new AccountHandOff($this->account('default'), HandOffCause::Limit, $this->account('default'), $this->at());
    }

    public function testAStoredHandOffWrittenByHandReadsBack(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($this->stored(self::row()));

        self::assertEquals(new AccountHandOff($this->account('default'), HandOffCause::Limit, $this->account('team'), $this->at()), $this->handOffs($ledger)->latestHandOffOf(Provider::ClaudeCode));
    }

    /**
     * @param array<string, ?string> $fields
     */
    private static function row(array $fields = []): string
    {
        return json_encode([
            'left_provider' => 'claude_code',
            'left' => 'default',
            'cause' => 'limit',
            'took_provider' => 'claude_code',
            'took' => 'team',
            'at' => self::AT,
            ...$fields,
        ], JSON_THROW_ON_ERROR);
    }

    private function handOffs(Ledger $ledger): LedgerAccountPicks
    {
        return new LedgerAccountPicks($ledger, new LedgerPayloads(StoredSerializerFactory::create()), StoredSerializerFactory::create(), new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')));
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-28T12:30:00+00:00');
    }

    private function stored(string $payload): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::AccountHandedOff, $payload, 'claude_code'), $this->at());
    }
}
