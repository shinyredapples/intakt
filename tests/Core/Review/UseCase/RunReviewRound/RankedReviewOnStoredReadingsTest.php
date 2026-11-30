<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use DateTimeZone;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\EveryAccountCoolingDown;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ReviewServerAccess;
use Intakt\Core\Ai\Contract\ReviewTools;
use Intakt\Core\Ai\Infrastructure\AccountCooldownWindows;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\AccountPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\CoolingAccounts;
use Intakt\Core\Ai\Infrastructure\ModelWaits;
use Intakt\Core\Ai\Infrastructure\SendFailures;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Ai\Infrastructure\TypedRejectionConverter;
use Intakt\Core\Budget\Contract\AccountHandOff;
use Intakt\Core\Budget\Contract\AccountPick;
use Intakt\Core\Budget\Contract\HandOffCause;
use Intakt\Core\Budget\Contract\LeftOutAccount;
use Intakt\Core\Budget\Contract\RankedAccounts;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Contract\WindowUse;
use Intakt\Core\Budget\Domain\AccountRoom;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Core\Budget\Infrastructure\LedgerAccountPicks;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\JobReviewer;
use Intakt\Core\Review\Contract\ReviewServerAccesses;
use Intakt\Core\Review\Domain\ReviewerState;
use Intakt\Core\Review\Infrastructure\JudgeAgent;
use Intakt\Core\Review\Infrastructure\JudgePrompt;
use Intakt\Core\Review\Infrastructure\LiveProgress;
use Intakt\Core\Review\Infrastructure\ReviewerAgent;
use Intakt\Core\Review\Infrastructure\ReviewerRuns;
use Intakt\Core\Review\Infrastructure\ReviewerStopping;
use Intakt\Core\Review\Infrastructure\ReviewerToolboxFactory;
use Intakt\Core\Review\Infrastructure\StopRequests;
use Intakt\Core\Review\Infrastructure\StreamingFallbacks;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerLeases;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerRateLimited;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewerHandler;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\AccountLimitedVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Plugin\Vendor\Contract\ProviderRateLimited;
use Intakt\Plugin\Vendor\Contract\Vendor;
use Intakt\Tests\Core\Ai\Infrastructure\FailingWhenRead;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Budget\ReadingsInMemory;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Core\Review\Contract\VerdictDocument;
use Intakt\Tests\Core\Review\Infrastructure\RemembersNothing;
use Intakt\Tests\Core\Review\RecordedRoundUpdates;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Agent\MessageStore\InMemoryMessageStore;
use Symfony\AI\Platform\Exception\RateLimitExceededException;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Result\TextResult;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\AI\Platform\TokenUsage\TokenUsage;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

// A review through the real vendor stack whose ranking reads the readings from the install's database, because the in-memory readings of the other ranking tests prove the rule and not the stored path a running install takes.
#[Group('persistence')]
#[CoversClass(AccountFailoverPlatform::class)]
#[CoversClass(MeasuredRoomRanking::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(AccountRoom::class)]
#[UsesClass(RankedAccounts::class)]
#[UsesClass(LeftOutAccount::class)]
#[UsesClass(DoctrineMeasuredUse::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(AccountReadingLock::class)]
#[UsesClass(Usage::class)]
#[UsesClass(UsageWindow::class)]
#[UsesClass(WindowReading::class)]
#[UsesClass(WindowUse::class)]
#[UsesClass(ReviewWithReviewerHandler::class)]
#[UsesClass(ReviewerLeases::class)]
#[UsesClass(ReviewerRateLimited::class)]
#[UsesClass(AccountLimitedVendor::class)]
#[UsesClass(SymfonyAiVendor::class)]
#[UsesClass(UsageLedger::class)]
#[UsesClass(VendorAccountLimit::class)]
#[UsesClass(ProviderRateLimited::class)]
#[UsesClass(AccountCooldownWindows::class)]
#[UsesClass(AccountPlatform::class)]
#[UsesClass(ModelWaits::class)]
#[UsesClass(CoolingAccounts::class)]
#[UsesClass(SendFailures::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(TypedRejectionConverter::class)]
#[UsesClass(EveryAccountCoolingDown::class)]
#[UsesClass(Account::class)]
#[UsesClass(LedgerAccountPicks::class)]
#[UsesClass(AccountPick::class)]
#[UsesClass(AccountHandOff::class)]
final class RankedReviewOnStoredReadingsTest extends KernelTestCase
{
    private RoundFixture $fixture;
    private DoctrineMeasuredUse $measured;
    private MeasuredRoomRanking $ranking;
    /** @var list<string> */
    private array $called = [];

    public function testAReviewWhoseFirstAccountIsAtItsStoredWeeklyCeilingGetsItsVerdictOnTheSecondWithNoRefusedCallFirst(): void
    {
        $this->store(Account::DEFAULT, 95.0, '+2 days');
        $this->store('team', 20.0, '+2 days');
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        $this->fixture->deliver($message, $this->vendorOnTwoAccounts());

        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($message->reviewerId)->state());
        self::assertSame(['team'], array_values(array_unique($this->called)));
        self::assertNotContains(LedgerEventKind::AccountCooledDown, $this->fixture->ledgerKinds());
        self::assertEquals(2, $this->fixture->entities->getConnection()->fetchOne('SELECT COUNT(*) FROM budget_window_reading'));
    }

    public function testAReviewThatStartsOnItsSecondAccountLeavesARowNamingThatAccountAndTheFirstOneAtItsCeiling(): void
    {
        $this->store(Account::DEFAULT, 95.0, '+2 days');
        $this->store('team', 20.0, '+2 days');
        $this->fixture->start(1);

        $this->fixture->deliver($this->fixture->bus->messages[0], $this->vendorOnTwoAccounts());

        $pick = new LedgerAccountPicks($this->fixture->ledger(), $this->fixture->ledgerPayloads(), StoredSerializerFactory::create(), new NullLogger())->latestOf(Provider::ClaudeCode);
        self::assertSame('team', $pick?->picked?->name);
        self::assertSame([Account::DEFAULT => $this->resetIn('+2 days')], array_column(array_map(static fn (LeftOutAccount $left): array => [$left->account->name, $left->resetsAt?->format(DATE_ATOM)], $pick->leftOut), 1, 0));
    }

    public function testAReviewWhoseEveryAccountIsAtAStoredCeilingSendsNoCallAndWaitsForTheEarliestReset(): void
    {
        $this->store(Account::DEFAULT, 95.0, '+2 days');
        $this->store('team', 95.0, '+3 hours');
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];

        try {
            $this->fixture->deliver($message, $this->vendorOnTwoAccounts());
            self::fail('A review started though every account is at a ceiling.');
        } catch (ReviewerRateLimited $wait) {
            self::assertSame(3 * 3600 * 1000, $wait->getRetryDelay());
        }

        self::assertSame([], $this->called);
        self::assertSame(ReviewerState::Queued, $this->fixture->reviewer($message->reviewerId)->state());
    }

    public function testARecordedPickWithEveryAccountAtAStoredCeilingStartsNoCallAndItsRowNamesEachAccountsReset(): void
    {
        $this->store(Account::DEFAULT, 95.0, '+2 days');
        $this->store('team', 95.0, '+3 hours');
        $this->fixture->start(1);
        $picks = new LedgerAccountPicks($this->fixture->ledger(), $this->fixture->ledgerPayloads(), StoredSerializerFactory::create(), new NullLogger());

        try {
            $this->fixture->deliver($this->fixture->bus->messages[0], $this->vendorOnTwoAccounts());
            self::fail('A review started though every account is at a ceiling.');
        } catch (ReviewerRateLimited) {
        }

        $pick = $picks->latestOf(Provider::ClaudeCode);
        self::assertSame([], $this->called);
        self::assertInstanceOf(AccountPick::class, $pick);
        self::assertNull($pick->picked);
        self::assertSame([Account::DEFAULT => $this->resetIn('+2 days'), 'team' => $this->resetIn('+3 hours')], array_column(array_map(static fn (LeftOutAccount $left): array => [$left->account->name, $left->resetsAt?->format(DATE_ATOM)], $pick->leftOut), 1, 0));
    }

    public function testAReviewLimitedMidCallOnItsFirstRankedAccountGetsItsVerdictFromTheSecondAndTheLedgerHoldsThePickAndTheHandOff(): void
    {
        $this->store(Account::DEFAULT, 20.0, '+2 days');
        $this->store('team', 40.0, '+2 days');
        $this->fixture->start(1);
        $message = $this->fixture->bus->messages[0];
        $picks = new LedgerAccountPicks($this->fixture->ledger(), $this->fixture->ledgerPayloads(), StoredSerializerFactory::create(), new NullLogger());
        $before = $this->fixture->ledgerKinds();

        $this->fixture->deliver($message, $this->vendorOnTwoAccounts(new FailingWhenRead(new RateLimitExceededException(3600))));

        self::assertSame([LedgerEventKind::ReviewStarted], $before);
        self::assertSame(ReviewerState::Verdict, $this->fixture->reviewer($message->reviewerId)->state());
        self::assertSame(['team'], $this->called);
        self::assertSame([
            LedgerEventKind::ReviewStarted,
            LedgerEventKind::ReviewerStarted,
            LedgerEventKind::UsageRecorded,
            LedgerEventKind::AccountPicked,
            LedgerEventKind::AccountCooledDown,
            LedgerEventKind::AccountHandedOff,
            LedgerEventKind::UsageRecorded,
            LedgerEventKind::VerdictReceived,
            LedgerEventKind::ReviewerFindingsRecorded,
        ], $this->fixture->ledgerKinds());
        self::assertSame(Account::DEFAULT, $picks->latestOf(Provider::ClaudeCode)?->picked?->name);
        $handOff = $picks->latestHandOffOf(Provider::ClaudeCode);
        self::assertSame([Account::DEFAULT, HandOffCause::Limit, 'team'], [$handOff?->left->name, $handOff?->cause, $handOff?->took->name]);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->measured = new DoctrineMeasuredUse($this->fixture->entities, $this->fixture->clock, new EventDispatcher(), new AccountReadingLock(new LockFactory(new InMemoryStore())));
        $picks = new LedgerAccountPicks($this->fixture->ledger(), $this->fixture->ledgerPayloads(), StoredSerializerFactory::create(), new NullLogger());
        $this->ranking = new MeasuredRoomRanking(new DoctrineHolds($this->fixture->entities, $this->fixture->clock), new CeilingStartGuard($this->measured, $this->fixture->clock, ['five-hour' => 90.0, 'weekly' => 90.0]), $picks, $this->fixture->clock);
        $this->called = [];
    }

    private function store(string $name, float $weeklyPercent, string $resetsIn): void
    {
        $reading = new WindowReading(new Account(Provider::ClaudeCode, $name), UsageWindow::Weekly, new Usage($weeklyPercent, $this->fixture->clock->now()->modify($resetsIn)));

        self::assertSame(ReadingOutcome::Recorded, $this->measured->record($reading));
    }

    private function vendorOnTwoAccounts(?PlatformInterface $default = null): Vendor
    {
        $clock = $this->fixture->clock;
        $resolver = new ConfiguredTierResolver(['alpha' => ['tiers' => ['standard' => ['provider' => 'claude_code', 'model' => 'big']]]], []);
        $cooldowns = new AccountCooldownWindows(new ReadingsInMemory($clock), new ArrayAdapter(), new LockFactory(new InMemoryStore()), $clock, $this->fixture->ledger(), new NullLogger(), StoredSerializerFactory::create(), [Provider::ClaudeCode->value => [Account::DEFAULT, 'team']]);
        $platforms = [Account::DEFAULT => $default ?? $this->answering(Account::DEFAULT), 'team' => $this->answering('team')];
        $picks = new LedgerAccountPicks($this->fixture->ledger(), $this->fixture->ledgerPayloads(), StoredSerializerFactory::create(), new NullLogger());
        $accounts = new AccountFailoverPlatform(Provider::ClaudeCode, $platforms, $cooldowns, $clock, new NullLogger(), new NoPinnedProviderCooldowns(), $this->ranking, $picks);
        $tiers = new TierPlatform($resolver, new ServiceLocator([Provider::ClaudeCode->value => static fn (): PlatformInterface => $accounts]), $cooldowns, new NullLogger());
        $reviewer = new ReviewerAgent(RemembersNothing::prompt(), new ReviewerToolboxFactory()->create(...), new ReviewerRuns(new InMemoryMessageStore(), new StreamingFallbacks(new InMemoryLedger(), new NullLogger()), new LiveProgress(new RecordedRoundUpdates()), new ReviewerStopping(new StopRequests(new InMemoryLedger(), new LedgerPayloads(StoredSerializerFactory::create())))));
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 3);
        $servers = self::createStub(ReviewServerAccesses::class);
        $servers->method('forRound')->willReturn(new ReviewServerAccess('intakt-review', 'http://localhost:7780/mcp/review', 'round-credential', new ReviewTools('read_file')));
        $vendor = new SymfonyAiVendor($tiers, $resolver, $reviewer, new JudgeAgent(new JudgePrompt(new Fence())), new UsageLedger($this->fixture->ledger(), $clock, new NullLogger(), StoredSerializerFactory::create()), $limit, $clock, $servers, self::createStub(JobReviewer::class));

        return new AccountLimitedVendor($vendor, $resolver, $cooldowns);
    }

    private function answering(string $name): PlatformInterface
    {
        return MockPlatformFactory::createPlatform(function () use ($name): TextResult {
            $this->called[] = $name;
            $answer = new TextResult(VerdictDocument::fromTheDesign()->with('resolved', [])->json());
            $answer->getMetadata()->add('token_usage', new TokenUsage(
                promptTokens: 100,
                completionTokens: 20,
                totalTokens: 120,
                model: 'big',
            ));

            return $answer;
        }, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
    }

    private function resetIn(string $resetsIn): string
    {
        return $this->fixture->clock->now()->modify($resetsIn)->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);
    }
}
