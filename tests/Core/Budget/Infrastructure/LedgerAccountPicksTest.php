<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\LeftOutCause;
use Intakt\Core\Budget\Infrastructure\AccountHandedOff;
use Intakt\Core\Budget\Infrastructure\AccountPicked;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Core\Budget\Infrastructure\PickedLeftOut;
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
#[CoversClass(AccountPicked::class)]
#[CoversClass(AccountHandedOff::class)]
#[UsesClass(AccountHandOff::class)]
#[CoversClass(PickedLeftOut::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(Account::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerPayloads::class)]
#[UsesClass(PayloadDefaults::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(AppendResult::class)]
final class LedgerAccountPicksTest extends TestCase
{
    use AssertsLoggedErrors;

    private const string AT = '2026-11-28T12:00:00+00:00';
    private const string RESET = '2026-12-01T10:00:00+00:00';

    public function testARecordedPickReadsBackWithThePickedAccountAndEachLeftOutAccountsCauseAndReset(): void
    {
        $picks = $this->picks(new InMemoryLedger());
        $pick = new AccountPick(Provider::ClaudeCode, $this->account('team'), [
            new LeftOutAccount($this->account('main'), LeftOutCause::AtWeeklyCeiling, $this->reset()),
            new LeftOutAccount($this->account('spare'), LeftOutCause::CoolingDown, null),
        ], $this->at());

        $picks->record($pick);

        self::assertEquals($pick, $picks->latestOf(Provider::ClaudeCode));
    }

    public function testAPickWithNoAccountPickedReadsBackAsNonePicked(): void
    {
        $picks = $this->picks(new InMemoryLedger());
        $leftOut = [new LeftOutAccount($this->account('main'), LeftOutCause::AtShortWindowCeiling, $this->reset())];

        $picks->record(new AccountPick(Provider::ClaudeCode, null, $leftOut, $this->at()));

        $read = $picks->latestOf(Provider::ClaudeCode);
        self::assertInstanceOf(AccountPick::class, $read);
        self::assertNull($read->picked);
        self::assertEquals($leftOut, $read->leftOut);
    }

    public function testALeftOutAccountOfAnotherProviderReadsBackWithItsOwnProvider(): void
    {
        $picks = $this->picks(new InMemoryLedger());
        $pick = new AccountPick(Provider::ClaudeCode, $this->account('team'), [
            new LeftOutAccount(new Account(Provider::Codex, 'team'), LeftOutCause::AtWeeklyCeiling, $this->reset()),
        ], $this->at());

        $picks->record($pick);

        self::assertSame(Provider::Codex, $picks->latestOf(Provider::ClaudeCode)?->leftOut[0]->account->provider);
    }

    public function testAMomentInAnotherZoneIsStoredAndReadBackInUtc(): void
    {
        $ledger = new InMemoryLedger();
        $picks = $this->picks($ledger);

        $picks->record(new AccountPick(Provider::ClaudeCode, $this->account('team'), [], new DateTimeImmutable('2026-11-28T14:00:00+02:00')));

        self::assertSame(self::AT, $picks->latestOf(Provider::ClaudeCode)?->at->format(DATE_ATOM));
    }

    public function testTheLatestPickOfAProviderIsItsNewestOne(): void
    {
        $picks = $this->picks(new InMemoryLedger());
        $picks->record(new AccountPick(Provider::ClaudeCode, $this->account('main'), [], $this->at()));
        $picks->record(new AccountPick(Provider::ClaudeCode, $this->account('team'), [], $this->at()));

        self::assertSame('team', $picks->latestOf(Provider::ClaudeCode)?->picked?->name);
    }

    public function testAPickOfAnotherProviderIsNotRead(): void
    {
        $picks = $this->picks(new InMemoryLedger());
        $picks->record(new AccountPick(Provider::Codex, new Account(Provider::Codex, 'main'), [], $this->at()));

        self::assertNull($picks->latestOf(Provider::ClaudeCode));
    }

    public function testTheLatestPickIsOneNewestRowAndNeverTheProvidersHistory(): void
    {
        $ledger = $this->createMock(Ledger::class);
        $ledger->expects(self::once())->method('newestOfKindAbout')->with(LedgerEventKind::AccountPicked, 'claude_code')->willReturn($this->stored(self::row()));
        $ledger->expects(self::never())->method('readOfKindAbout');

        self::assertSame('team', $this->picks($ledger)->latestOf(Provider::ClaudeCode)?->picked?->name);
    }

    public function testARecordedHandOffIsOneAccountHandedOffRowAboutTheProviderNamingBothAccountsAndTheLimit(): void
    {
        $ledger = new InMemoryLedger();

        $this->picks($ledger)->recordHandOff(new AccountHandOff(Provider::ClaudeCode, $this->account('main'), AccountHandOff::CAUSE_LIMIT, $this->account('team'), $this->at()));

        $rows = iterator_to_array($ledger->readOfKindAbout(LedgerEventKind::AccountHandedOff, 'claude_code'), false);
        self::assertCount(1, $rows);
        self::assertSame('{"provider":"claude_code","left":"main","cause":"limit","taken_by":"team","at":"'.self::AT.'"}', $rows[0]->event->payload);
    }

    public function testAFailedHandOffAppendIsLoggedAndNotThrown(): void
    {
        $this->picks(new InMemoryLedger(0))->recordHandOff(new AccountHandOff(Provider::ClaudeCode, $this->account('main'), AccountHandOff::CAUSE_LIMIT, $this->account('team'), $this->at()));

        self::assertLoggedError('error', 'A hand-off of provider claude_code was not recorded.');
    }

    public function testAFailedAppendIsLoggedAndNotThrown(): void
    {
        $picks = $this->picks(new InMemoryLedger(0));

        $picks->record(new AccountPick(Provider::ClaudeCode, $this->account('team'), [], $this->at()));

        self::assertLoggedError('error', 'An account pick of provider claude_code was not recorded.');
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function rowsThatDoNotFit(): iterable
    {
        yield 'a reset on February 30' => [self::row(['resets_at' => '2026-02-30T10:00:00+00:00'])];
        yield 'a reset with an offset written +0000' => [self::row(['resets_at' => '2026-12-01T10:00:00+0000'])];
        yield 'a reset that ends in a NUL byte' => [self::row(['resets_at' => self::RESET."\0"])];
        yield 'an unknown cause' => [self::row(['cause' => 'tired'])];
        yield 'a left-out account name the configuration refuses' => [self::row(['account' => 'Main'])];
        yield 'a left-out account of an unknown provider' => [self::row(['provider' => 'nobody'])];
        yield 'a picked account name the configuration refuses' => [self::row(pick: ['picked' => 'Team'])];
        yield 'a time that is no ATOM moment' => [self::row(pick: ['at' => '2026-11-28 12:00'])];
        yield 'a time that ends in a NUL byte' => [self::row(pick: ['at' => self::AT."\0"])];
        yield 'another provider in the payload' => [self::row(pick: ['provider' => 'codex'])];
        yield 'no JSON' => ['{"provider":'];
    }

    #[DataProvider('rowsThatDoNotFit')]
    public function testAStoredRowThatDoesNotFitReadsAsNoPick(string $payload): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($this->stored($payload));

        self::assertNull($this->picks($ledger)->latestOf(Provider::ClaudeCode));
    }

    public function testAStoredRowWrittenByHandReadsBack(): void
    {
        $ledger = self::createStub(Ledger::class);
        $ledger->method('newestOfKindAbout')->willReturn($this->stored(self::row()));

        $read = $this->picks($ledger)->latestOf(Provider::ClaudeCode);

        self::assertEquals(new AccountPick(Provider::ClaudeCode, $this->account('team'), [new LeftOutAccount($this->account('main'), LeftOutCause::AtWeeklyCeiling, $this->reset())], $this->at()), $read);
    }

    /**
     * @param array<string, string> $leftOut
     * @param array<string, string> $pick
     */
    private static function row(array $leftOut = [], array $pick = []): string
    {
        return json_encode([
            'provider' => 'claude_code',
            'picked' => 'team',
            'left_out' => [[...['provider' => 'claude_code', 'account' => 'main', 'cause' => 'weekly-ceiling', 'resets_at' => self::RESET], ...$leftOut]],
            'at' => self::AT,
            ...$pick,
        ], JSON_THROW_ON_ERROR);
    }

    private function picks(Ledger $ledger): LedgerAccountPicks
    {
        return new LedgerAccountPicks($ledger, new LedgerPayloads(StoredSerializerFactory::create()), StoredSerializerFactory::create(), new RecordingLogger(LogRecords::ofThisRun() ?? self::fail('No test log records.')));
    }

    private function account(string $name): Account
    {
        return new Account(Provider::ClaudeCode, $name);
    }

    private function reset(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-01T10:00:00+00:00');
    }

    private function at(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-11-28T12:00:00+00:00');
    }

    private function stored(string $payload): RecordedEvent
    {
        return new RecordedEvent(Uuid::v7(), new LedgerEvent(LedgerEventKind::AccountPicked, $payload, 'claude_code'), $this->at());
    }
}
