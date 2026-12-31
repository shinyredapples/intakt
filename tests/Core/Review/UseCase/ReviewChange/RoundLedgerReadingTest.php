<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReviewChange;

use Closure;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ApprovalProof;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\ModelNames;
use Intakt\Core\Review\Contract\RoundCost;
use Intakt\Core\Review\Contract\RoundCostList;
use Intakt\Core\Review\Contract\RoundTokens;
use Intakt\Core\Review\Contract\RoundUsage;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\Review\UseCase\ReviewChange\ReviewerFigures;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Core\Review\UseCase\ReviewChange\RoundUsageRows;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenUsageRow;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageSettled;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageUnsettled;
use Intakt\Tests\Core\Dashboard\UseCase\DashboardLedger;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\AI\Platform\Bridge\ClaudeCode\TokenUsageExtractor as ClaudeCodeUsage;
use Symfony\AI\Platform\Bridge\Generic\Completions\TokenUsageExtractor as CompletionsUsage;
use Symfony\AI\Platform\Result\InMemoryRawResult;
use Symfony\AI\Platform\TokenUsage\TokenUsageInterface;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use WeakReference;

#[Group('persistence')]
#[CoversClass(RoundLedgerReading::class)]
#[CoversClass(RoundUsageRows::class)]
#[CoversClass(RoundUsage::class)]
#[CoversClass(LedgerPayloads::class)]
#[CoversClass(RoundCostList::class)]
#[CoversClass(RoundCost::class)]
#[UsesClass(RoundTokens::class)]
#[UsesClass(Cost::class)]
#[UsesClass(ConfiguredPrices::class)]
#[UsesClass(VerdictStepDone::class)]
#[UsesClass(VerdictStepDoneFinding::class)]
#[UsesClass(DroppedFinding::class)]
#[UsesClass(UsageStarted::class)]
#[UsesClass(UsageSettled::class)]
#[UsesClass(UsageUnsettled::class)]
#[UsesClass(TokenUsageRow::class)]
#[UsesClass(TokenFigures::class)]
#[UsesClass(ReviewerFigures::class)]
#[UsesClass(ModelNames::class)]
final class RoundLedgerReadingTest extends KernelTestCase
{
    private const string ROUND = '0192a000-0000-7000-8000-000000000001';

    private const string OTHER_ROUND = '0192a000-0000-7000-8000-000000000002';

    private const string THIRD_ROUND = '0192a000-0000-7000-8000-000000000003';

    // Six, because the lookup by round returns the round's two started rows and the lookup by call returns them again with their two settled rows.
    private const int OWN_ROWS = 2 + 4;

    private RoundFixture $fixture;

    private Ledger $ledger;

    public function testTheTokensOfACallRecordedTheWayUsageLedgerRecordsItAreCounted(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');

        self::assertSame([1, 100, 20, 120], $this->tokensOf(self::ROUND));
    }

    public function testAnAnthropicCallCountsItsCacheReadsAndWritesInThePromptAndSumsTheTotal(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'settled', 'usages' => [['account' => 'anthropic.default', 'prompt' => 4, 'cached' => 39500, 'cache_creation' => 1500, 'cache_read' => 38000, 'total' => null] + $this->usage()]]);

        $tokens = $this->reading()->tokensOf(self::ROUND);

        self::assertEquals(new RoundTokens(1, 39504, 38000, 1500, 0, 20, 39524), $tokens);
    }

    public function testTheTokensAnUnsettledCallSpentAreCounted(): void
    {
        $this->recordCall('c1', self::ROUND, 'unsettled');

        self::assertSame([1, 100, 20, 120], $this->tokensOf(self::ROUND));
    }

    public function testACallStartedWithoutARoundIdCountsForNoRound(): void
    {
        $this->recordCall('c1', null, 'settled');

        self::assertSame([0, 0, 0, 0], $this->tokensOf(self::ROUND));
    }

    public function testTwoRoundsOfOneProjectWhoseCallsInterleaveEachCountOnlyTheirOwn(): void
    {
        $this->append(LedgerEventKind::ReviewStarted, ['round' => self::ROUND, 'project' => 'alpha', 'reviewers' => 1]);
        $this->append(LedgerEventKind::ReviewStarted, ['round' => self::OTHER_ROUND, 'project' => 'alpha', 'reviewers' => 1]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'a1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'b1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::OTHER_ROUND]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'b1', 'phase' => 'settled', 'usages' => [['account' => null, 'prompt' => 500, 'completion' => 50, 'total' => 550]]]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'a1', 'phase' => 'settled', 'usages' => [['account' => null, 'prompt' => 100, 'completion' => 20, 'total' => 120]]]);

        self::assertSame([1, 100, 20, 120], $this->tokensOf(self::ROUND));
        self::assertSame([1, 500, 50, 550], $this->tokensOf(self::OTHER_ROUND));
    }

    public function testAUsageRowThatIsNotJsonIsSkipped(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::UsageRecorded, '{"call": "c1", "phase": "settled"'))->succeeded());
        $this->recordCall('c1', self::ROUND, 'settled');

        self::assertSame([1, 100, 20, 120], $this->tokensOf(self::ROUND));
    }

    public function testARoundsCostIsItsCallsPricedByTheirModel(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->recordCall('c2', self::ROUND, 'unsettled');

        self::assertEqualsWithDelta(2 * (100 * 2.0 + 20 * 10.0) / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testARoundWithACallOfAModelWithoutAPriceHasAnUnknownCostNamingTheModel(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::ROUND, 'model' => 'small']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'settled', 'usages' => [$this->usage()]]);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, ['small']], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testAClaudeCodeCallWhoseAnswerNamesNoModelIsPricedByTheModelItsTierResolvedTo(): void
    {
        $usage = new ClaudeCodeUsage()->extract(new InMemoryRawResult(['usage' => ['input_tokens' => 100, 'output_tokens' => 20]]));

        $this->recordAnswer('c1', 'big', $usage);

        self::assertEqualsWithDelta((100 * 2.0 + 20 * 10.0) / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testAnApiCallAnsweredByADatedSnapshotIsPricedByTheModelItsTierNamed(): void
    {
        $usage = new CompletionsUsage()->extract(new InMemoryRawResult(['model' => 'big-2026-08-07', 'usage' => ['prompt_tokens' => 100, 'completion_tokens' => 20, 'total_tokens' => 120]]));

        $this->recordAnswer('c1', 'big', $usage);

        self::assertEqualsWithDelta((100 * 2.0 + 20 * 10.0) / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testACallStartedBeforeTheModelWasKeptHasAnUnknownCostSayingSo(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'settled', 'usages' => [$this->usage()]]);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, [ConfiguredPrices::NO_MODEL]], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testAnUnsettledCallOfAModelWithoutAPriceThatRecordedNoUsageHasAnUnknownCostNamingTheModel(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'strong', 'round' => self::ROUND, 'model' => 'unpriced']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'unsettled', 'failure' => 'RuntimeException', 'usages' => []]);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, ['unpriced']], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testAnUnsettledCallOfAPricedModelThatRecordedNoUsageCostsNothing(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'strong', 'round' => self::ROUND, 'model' => 'big']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'unsettled', 'failure' => 'RuntimeException', 'usages' => []]);

        self::assertSame(0.0, $this->reading()->costOf(self::ROUND)->usd);
    }

    public function testAStartedCallOfAModelWithoutAPriceThatNeverEndedHasAnUnknownCostNamingTheModel(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'strong', 'round' => self::ROUND, 'model' => 'unpriced']);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, ['unpriced']], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testAStartedCallOfAPricedModelThatNeverEndedCostsNothing(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'strong', 'round' => self::ROUND, 'model' => 'big']);

        self::assertSame(0.0, $this->reading()->costOf(self::ROUND)->usd);
    }

    public function testASettledCallBesideANeverEndedCallOfAModelWithoutAPriceHasAnUnknownCost(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::ROUND, 'model' => 'small']);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, ['small']], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testANeverEndedCallOfAModelWithoutAPriceInAnotherRoundAddsNothing(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'strong', 'round' => self::OTHER_ROUND, 'model' => 'unpriced']);

        self::assertSame(0.0, $this->reading()->costOf(self::ROUND)->usd);
    }

    public function testARoundWithACallWhoseUsageLacksInputTokensHasAnUnknownCostInsteadOfTheOutputOnlySum(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND, 'model' => 'big']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'settled', 'usages' => [['account' => 'anthropic.default', 'prompt' => null, 'completion' => 3000, 'total' => null] + $this->usage()]]);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, [], 'unknown'], [$cost->usd, [...$cost->unpriced], $cost->reading()]);
    }

    public function testACallLackingInputTokensOfAModelWithoutAPriceStillNamesTheModel(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::ROUND, 'model' => 'small']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'settled', 'usages' => [['prompt' => null] + $this->usage()]]);

        $cost = $this->reading()->costOf(self::ROUND);

        self::assertSame([null, ['small']], [$cost->usd, [...$cost->unpriced]]);
    }

    public function testACallReportingZeroInputTokensIsStillPriced(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND, 'model' => 'big']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'settled', 'usages' => [['prompt' => 0] + $this->usage()]]);

        self::assertEqualsWithDelta(20 * 10.0 / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testARoundWithoutCallsCostsNothing(): void
    {
        $this->recordCall('c1', self::OTHER_ROUND, 'settled');

        self::assertSame(0.0, $this->reading()->costOf(self::ROUND)->usd);
    }

    public function testTheRoundsOfOnePageArePricedFromTwoReadsOfTheLedger(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->recordCall('c2', self::OTHER_ROUND, 'settled');
        $counting = new ReadCountingLedger($this->ledger);

        $this->reading($counting)->costsOf(self::ROUND, self::OTHER_ROUND, self::THIRD_ROUND);

        self::assertSame(2, $counting->reads);
    }

    public function testPricingOneRoundAmongThousandsOfUnrelatedCallsFetchesOnlyItsOwnUsageRows(): void
    {
        $counting = new ReadCountingLedger($this->ledgerWithHistory(2000));

        $cost = $this->reading($counting)->costOf(self::ROUND);

        self::assertEqualsWithDelta(2 * 5 * (100 * 2.0 + 20 * 10.0) / 1_000_000, $cost->usd, 1e-12);
        $this->assertOnlyTheRoundsOwnRowsWereFetched($counting);
    }

    public function testCountingTheTokensOfOneRoundAmongThousandsOfUnrelatedCallsFetchesOnlyItsOwnUsageRows(): void
    {
        $counting = new ReadCountingLedger($this->ledgerWithHistory(2000));

        $tokens = $this->reading($counting)->tokensOf(self::ROUND);

        self::assertSame([2, 1000], [$tokens->calls, $tokens->prompt]);
        $this->assertOnlyTheRoundsOwnRowsWereFetched($counting);
    }

    public function testTheFiguresOfARoundsReviewersAmongThousandsOfUnrelatedCallsFetchOnlyTheRoundsOwnUsageRows(): void
    {
        $counting = new ReadCountingLedger($this->ledgerWithHistory(2000));

        $figures = $this->reading($counting)->figuresOfReviewers(self::ROUND, ['r1'])['r1'];

        self::assertSame(2, $figures->tokens->calls);
        $this->assertOnlyTheRoundsOwnRowsWereFetched($counting);
    }

    public function testARoundWithoutCallsIsPricedWithoutLookingUpAnyCall(): void
    {
        $this->recordCall('c1', self::OTHER_ROUND, 'settled');
        $counting = new ReadCountingLedger($this->ledger);

        $cost = $this->reading($counting)->costOf(self::ROUND);

        self::assertSame([0.0, 1, 0], [$cost->usd, $counting->reads, $counting->rows]);
    }

    public function testAStartedRowOfAnotherRoundThatMentionsTheRoundsIdAddsNothingToItsCost(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c9', 'phase' => 'started', 'project' => self::ROUND, 'tier' => 'standard', 'round' => self::OTHER_ROUND, 'model' => 'big']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c9', 'phase' => 'settled', 'usages' => [$this->usage()]]);

        self::assertEqualsWithDelta((100 * 2.0 + 20 * 10.0) / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testAnEndingRowOfAnotherCallThatMentionsTheRoundsCallIdAddsNothingToItsCost(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c9', 'phase' => 'settled', 'usages' => [['account' => 'c1'] + $this->usage()]]);

        self::assertEqualsWithDelta((100 * 2.0 + 20 * 10.0) / 1_000_000, $this->reading()->costOf(self::ROUND)->usd, 1e-12);
    }

    public function testRoundsArePricedFromTheGivenUsageRowsWithoutAnotherRead(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $rows = $this->ledger->readOfKind(LedgerEventKind::UsageRecorded);
        $given = RoundUsage::from(iterator_to_array($rows, false), new LedgerPayloads(StoredSerializerFactory::create()));
        $this->recordCall('c2', self::ROUND, 'settled');
        $counting = new ReadCountingLedger($this->ledger);

        $cost = $this->reading($counting)->costsIn($given, self::ROUND)->of(self::ROUND);

        self::assertEqualsWithDelta((100 * 2.0 + 20 * 10.0) / 1_000_000, $cost->usd, 1e-12);
        self::assertSame(0, $counting->reads);
    }

    public function testPricingReadsEachKnownPhaseOnceEvenWhenTheLookupFindsTheStartTwice(): void
    {
        $this->recordCall('c1', self::ROUND, 'unsettled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'other', 'usages' => [$this->usage()]]);
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects(self::exactly(2))->method('deserialize')->willReturnCallback(StoredSerializerFactory::create()->deserialize(...));
        $prices = new ConfiguredPrices(['big' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.2, 'cache_write' => 2.5]]);
        $reading = new RoundLedgerReading($this->ledger, new LedgerPayloads($serializer), $prices);

        self::assertSame('0.0004 USD', $reading->costOf(self::ROUND)->reading());
    }

    public function testEveryReadableEndingCountsEvenOneBeforeTheStartButAnUnsettledRowNeedsItsFailure(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'settled', 'usages' => [$this->usage()]]);
        $this->recordCall('c1', self::ROUND, 'unsettled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'unsettled', 'usages' => [$this->usage()]]);

        self::assertSame([1, 200, 40, 240], $this->tokensOf(self::ROUND));
        self::assertSame('0.0008 USD', $this->reading()->costOf(self::ROUND)->reading());
    }

    public function testEachRoundOfABatchIsPricedByTheModelsOfItsOwnCalls(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->recordCall('c2', self::ROUND, 'unsettled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c3', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::OTHER_ROUND, 'model' => 'cheap']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c3', 'phase' => 'settled', 'usages' => [$this->usage()]]);

        $costs = $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND);

        self::assertEqualsWithDelta([2 * (100 * 2.0 + 20 * 10.0) / 1_000_000, (100 * 1.0 + 20 * 4.0) / 1_000_000], [$costs->of(self::ROUND)->usd, $costs->of(self::OTHER_ROUND)->usd], 1e-12);
    }

    public function testARoundOfAnUnpricedModelStaysUnknownInABatchWhileTheOtherRoundKeepsItsFigure(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::OTHER_ROUND, 'model' => 'small']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'settled', 'usages' => [$this->usage()]]);

        $costs = $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND);

        self::assertSame([(100 * 2.0 + 20 * 10.0) / 1_000_000, null, ['small']], [$costs->of(self::ROUND)->usd, $costs->of(self::OTHER_ROUND)->usd, [...$costs->of(self::OTHER_ROUND)->unpriced]]);
    }

    public function testAStartedCallWithoutAnEndingRowMakesOnlyItsOwnRoundOfABatchUnknownOnAnUnpricedModel(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'light', 'round' => self::OTHER_ROUND, 'model' => 'small']);

        $costs = $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND);

        self::assertSame([(100 * 2.0 + 20 * 10.0) / 1_000_000, null, ['small']], [$costs->of(self::ROUND)->usd, $costs->of(self::OTHER_ROUND)->usd, [...$costs->of(self::OTHER_ROUND)->unpriced]]);
    }

    public function testTheUnpricedModelsOfARoundInABatchKeepTheOrderItsOwnCallsStarted(): void
    {
        foreach ([['shared', self::ROUND, 'alpha'], ['other', self::OTHER_ROUND, 'zeta'], ['shared', self::OTHER_ROUND, 'alpha']] as [$call, $round, $model]) {
            $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => $model]);
        }

        $reading = $this->reading();

        self::assertSame([...$reading->costOf(self::OTHER_ROUND)->unpriced], [...$reading->costsOf(self::ROUND, self::OTHER_ROUND)->of(self::OTHER_ROUND)->unpriced]);
    }

    public function testAUsageWithoutInputTokensMakesOnlyItsOwnRoundOfABatchUnknown(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::OTHER_ROUND, 'model' => 'big']);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c2', 'phase' => 'settled', 'usages' => [['prompt' => null] + $this->usage()]]);

        $costs = $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND);

        self::assertSame([(100 * 2.0 + 20 * 10.0) / 1_000_000, 'unknown'], [$costs->of(self::ROUND)->usd, $costs->of(self::OTHER_ROUND)->reading()]);
    }

    public function testARoundOfABatchWithoutCallsCostsNothing(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');

        self::assertSame(0.0, $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND)->of(self::OTHER_ROUND)->usd);
    }

    public function testARoundsCostAloneIsItsCostInABatch(): void
    {
        $this->recordCall('c1', self::ROUND, 'settled');
        $this->recordCall('c2', self::OTHER_ROUND, 'unsettled');

        self::assertEquals($this->reading()->costOf(self::OTHER_ROUND), $this->reading()->costsOf(self::ROUND, self::OTHER_ROUND)->of(self::OTHER_ROUND));
    }

    public function testTheCostOfARoundTheBatchDidNotAskForIsRefused(): void
    {
        $costs = $this->reading()->costsOf(self::ROUND);

        $this->expectException(InvalidArgumentException::class);

        $costs->of(self::OTHER_ROUND);
    }

    public function testTheModelsOfAReviewerAreTheModelsItsCallsInTheRoundRanOnEachNamedOnce(): void
    {
        foreach ([['c1', 'r1', self::ROUND, 'big'], ['c2', 'r1', self::ROUND, 'small'], ['c3', 'r1', self::ROUND, 'big'], ['c4', 'r2', self::ROUND, 'other'], ['c5', 'r1', self::OTHER_ROUND, 'later']] as [$call, $reviewer, $round, $model]) {
            $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => $model, 'reviewer' => $reviewer]);
        }

        self::assertSame(['big', 'small'], $this->modelsOf('r1'));
    }

    public function testAReviewerWhoseCallsStartedBeforeTheModelWasKeptNamesNoModel(): void
    {
        $this->append(LedgerEventKind::UsageRecorded, ['call' => 'c1', 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => self::ROUND, 'reviewer' => 'r1']);

        self::assertSame([], $this->modelsOf('r1'));
    }

    public function testEachReviewerOfARoundGetsOnlyTheTokensOfItsOwnCalls(): void
    {
        $this->recordReviewerCall('r1', 100);
        $this->recordReviewerCall('r1', 50);
        $this->recordReviewerCall('r2', 7);
        $this->recordReviewerCall('r1', 1000, self::OTHER_ROUND);

        $figures = $this->reading()->figuresOfReviewers(self::ROUND, ['r1', 'r2']);

        self::assertSame([[2, 150], [1, 7]], [[$figures['r1']->tokens->calls, $figures['r1']->tokens->prompt], [$figures['r2']->tokens->calls, $figures['r2']->tokens->prompt]]);
    }

    public function testAReviewerThatAnsweredHasADurationFromItsStartToItsVerdict(): void
    {
        $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, 'r1');
        $this->fixture->clock->sleep(3);
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r1', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live']);

        self::assertSame(3000, $this->millisecondsOf('r1'));
    }

    public function testEachReviewerOfARoundGetsTheProofOfItsOwnVerdict(): void
    {
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r1', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live', 'proof' => 'checkout-read']);
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r2', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live', 'proof' => 'change-cited']);
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r3', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live']);

        self::assertSame(['r1' => ApprovalProof::CheckoutRead, 'r2' => ApprovalProof::ChangeCited], $this->reading()->proofsOf(self::ROUND));
    }

    public function testTheLatestVerdictOfAReviewerDecidesItsProof(): void
    {
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r1', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live', 'proof' => 'checkout-read']);
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r1', ['decision' => 'approve', 'findings' => 0, 'mode' => 'live']);

        self::assertSame([], $this->reading()->proofsOf(self::ROUND));
    }

    public function testAVerdictOfAnotherRoundGivesTheReviewerNoProof(): void
    {
        $this->recordReviewerRow(LedgerEventKind::VerdictReceived, 'r1', ['round' => self::OTHER_ROUND, 'decision' => 'approve', 'findings' => 0, 'mode' => 'live', 'proof' => 'checkout-read']);

        self::assertSame([], $this->reading()->proofsOf(self::ROUND));
    }

    public function testAReviewerThatEndedBlockedHasADurationFromItsStartToItsBlockedRow(): void
    {
        $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, 'r1');
        $this->fixture->clock->sleep(1);
        $this->recordReviewerRow(LedgerEventKind::ReviewerBlocked, 'r1', ['reason' => 'its message was moved to the failure transport']);

        self::assertSame(1000, $this->millisecondsOf('r1'));
    }

    public function testAReviewerThatFailedOrWasStoppedHasADurationToItsLastEnd(): void
    {
        $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, 'r1');
        $this->fixture->clock->sleep(1);
        $this->recordReviewerRow(LedgerEventKind::ReviewerFailed, 'r1', ['failure' => 'quota']);
        $this->fixture->clock->sleep(1);
        $this->recordReviewerRow(LedgerEventKind::ReviewerStopped, 'r1');

        self::assertSame(2000, $this->millisecondsOf('r1'));
    }

    public function testAReviewerWithAStartAndNoEndRowHasNoDuration(): void
    {
        $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, 'r1');
        $this->recordReviewerRow(LedgerEventKind::ReviewerBlocked, 'r2', ['reason' => 'blocked']);

        self::assertNull($this->millisecondsOf('r1'));
    }

    public function testAnEndRowOfAnotherRoundGivesTheReviewerNoDuration(): void
    {
        $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, 'r1');
        $this->recordReviewerRow(LedgerEventKind::ReviewerBlocked, 'r1', ['round' => self::OTHER_ROUND, 'reason' => 'blocked']);

        self::assertNull($this->millisecondsOf('r1'));
    }

    public function testAReviewerTheLedgerNeverNamedHasNoTokensNoModelsAndNoDuration(): void
    {
        $figures = $this->reading()->figuresOfReviewers(self::ROUND, ['r1'])['r1'];

        self::assertSame([0, [], null], [$figures->tokens->calls, [...$figures->models], $figures->milliseconds]);
    }

    public function testReadingTheTokensOfARoundDoesNotRetainTheUsageOfOtherRounds(): void
    {
        foreach (['unrelated-one', 'unrelated-two', 'unrelated-three'] as $call) {
            $this->append(LedgerEventKind::UsageRecorded, ['call' => $call]);
        }

        $held = [];
        $reading = new RoundLedgerReading($this->ledger, new LedgerPayloads($this->unrelatedUsageSerializer($held)), new ConfiguredPrices([]));

        self::assertSame(0, $reading->tokensOf(self::ROUND)->calls);
    }

    public function testPricingOneRoundBesideManyUnrelatedEndedCallsGrowsPeakMemoryNoMoreThanTwiceWhatReadingItsTokensDoes(): void
    {
        $ledger = new DashboardLedger();
        $this->recordCallIn($ledger, 'target', self::ROUND);

        for ($call = 0; $call < 2000; ++$call) {
            $this->recordCallIn($ledger, 'unrelated-'.$call, 'history-'.$call);
        }

        $reading = $this->reading($ledger);
        $tokens = $this->peakMemoryGrowthOf(static fn (): int => $reading->tokensOf(self::ROUND)->calls);
        $cost = $this->peakMemoryGrowthOf(static fn (): ?float => $reading->costsOf(self::ROUND)->of(self::ROUND)->usd);

        self::assertLessThanOrEqual(2 * $tokens, $cost);
    }

    public function testUsageRowsOfAnotherRoundChangeNeitherTheRoundsTokensNorAReviewersTokens(): void
    {
        $this->recordReviewerCall('r1', 100);
        $before = $this->reading()->figuresOfReviewers(self::ROUND, ['r1'])['r1']->tokens;
        $tokensBefore = $this->reading()->tokensOf(self::ROUND);

        $this->recordReviewerCall('r1', 1000, self::OTHER_ROUND);
        $this->recordReviewerCall('r2', 500, self::OTHER_ROUND);

        self::assertEquals(
            [$tokensBefore, $before],
            [$this->reading()->tokensOf(self::ROUND), $this->reading()->figuresOfReviewers(self::ROUND, ['r1'])['r1']->tokens],
        );
    }

    public function testReadingTheFiguresOfARoundsReviewersReadsTheLedgerThreeTimesHoweverManyReviewersItHas(): void
    {
        foreach (['r1', 'r2', 'r3'] as $reviewer) {
            $this->recordReviewerRow(LedgerEventKind::ReviewerStarted, $reviewer);
            $this->recordReviewerCall($reviewer, 10);
            $this->recordReviewerRow(LedgerEventKind::ReviewerStopped, $reviewer);
        }
        $counting = new ReadCountingLedger($this->ledger);

        $this->reading($counting)->figuresOfReviewers(self::ROUND, ['r1', 'r2', 'r3']);

        self::assertSame(3, $counting->reads);
    }

    public function testTheActIdsOfAJudgeDoneRowInTodaysFormatAreRead(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['round' => self::OTHER_ROUND, 'act' => ['F9'], 'follow_ups' => [], 'findings' => []]);
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame(['F1', 'F3'], $this->actIdsOf(self::ROUND));
    }

    public function testAJudgeDoneRowThatIsNotJsonIsSkipped(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::JudgeDone, '{"round": "'.self::ROUND.'", "act": ["F2"]'))->succeeded());
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame(['F1', 'F3'], $this->actIdsOf(self::ROUND));
    }

    public function testTheDroppedFindingsOfAJudgeDoneRowAreReadWithTheirReasons(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['dropped' => [$this->dropped('F4')]] + $this->judgeDone(self::ROUND));

        self::assertEquals([new DroppedFinding('F4', Severity::P1, '`gone` is not defined.', 'src/A.php', 3, 'none of its 1 quoted code fragments is in the change')], $this->reading()->droppedOf(self::ROUND));
    }

    public function testAJudgeDoneRowWrittenBeforeDropReasonsWereRecordedReadsAsNoDroppedFindingsButKeepsItsActIds(): void
    {
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame([], $this->reading()->droppedOf(self::ROUND));
        self::assertSame(['F1', 'F3'], $this->actIdsOf(self::ROUND));
    }

    public function testAReviewersVoteIsReadAsTheJudgeStepCountedIt(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['votes' => ['reviewer-a' => 'approve']] + $this->judgeDone(self::ROUND));

        self::assertSame(['reviewer-a' => Decision::Approve], $this->reading()->votesOf(self::ROUND));
    }

    public function testAJudgeDoneRowWrittenBeforeVotesWereCountedReadsAsNoVotes(): void
    {
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame([], $this->reading()->votesOf(self::ROUND));
    }

    public function testTheVotesOfAnotherRoundAreNotRead(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['votes' => ['reviewer-a' => 'approve']] + $this->judgeDone('another-round'));

        self::assertSame([], $this->reading()->votesOf(self::ROUND));
    }

    public function testTheDroppedFindingsOfAnotherRoundAreNotRead(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['dropped' => [$this->dropped('F4')]] + $this->judgeDone(self::OTHER_ROUND));
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame([], $this->reading()->droppedOf(self::ROUND));
    }

    public function testTheJudgesSameCauseLinksAreReadFromTheRoundsJudgeDoneRow(): void
    {
        $this->append(LedgerEventKind::JudgeDone, ['same_cause' => ['F1' => 'F2']] + $this->judgeDone('another-round'));
        $this->append(LedgerEventKind::JudgeDone, ['same_cause' => ['F3' => 'F1']] + $this->judgeDone(self::ROUND));

        self::assertSame(['F3' => 'F1'], iterator_to_array($this->reading()->judgeDoneOf(self::ROUND)->sameCause ?? []));
    }

    public function testAJudgeDoneRowWrittenBeforeCausesWereLinkedReadsAsNoLinks(): void
    {
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::ROUND));

        self::assertSame([], iterator_to_array($this->reading()->judgeDoneOf(self::ROUND)->sameCause ?? ['missing' => 'row']));
    }

    public function testTheJudgesNotesAreReadFromTheRoundsJudgeDoneRow(): void
    {
        $findings = [['id' => 'F1', 'severity' => 'P1', 'text' => 'Broken.', 'verdict_note' => 'The branch is unreachable.'], ['id' => 'F2', 'severity' => 'P3', 'text' => 'Later.'], ['id' => 'F3', 'severity' => 'P2', 'text' => 'Untested.', 'verdict_note' => null]];
        $this->append(LedgerEventKind::JudgeDone, ['findings' => $findings] + $this->judgeDone(self::ROUND));

        $findings = $this->reading()->judgeDoneOf(self::ROUND)->findings ?? [];

        self::assertSame(['The branch is unreachable.', null, null], array_map(static fn (VerdictStepDoneFinding $finding): ?string => $finding->verdictNote, $findings));
    }

    public function testAJudgeDoneRowStoredWithTheOldNoteKeyStillYieldsItsNote(): void
    {
        $findings = [['id' => 'F1', 'severity' => 'P1', 'text' => 'Broken.', 'judge_note' => 'The branch is unreachable.']];
        $this->append(LedgerEventKind::JudgeDone, ['findings' => $findings] + $this->judgeDone(self::ROUND));

        $findings = $this->reading()->judgeDoneOf(self::ROUND)->findings ?? [];

        self::assertSame(['The branch is unreachable.'], array_map(static fn (VerdictStepDoneFinding $finding): ?string => $finding->verdictNote, $findings));
    }

    public function testARoundTheJudgeHasNotAnsweredHasNoJudgeDone(): void
    {
        $this->append(LedgerEventKind::JudgeDone, $this->judgeDone(self::OTHER_ROUND));

        self::assertNull($this->reading()->judgeDoneOf(self::ROUND));
    }

    public function testARoundTheJudgeHasNotAnsweredHasNoDroppedFindings(): void
    {
        self::assertSame([], $this->reading()->droppedOf(self::ROUND));
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
        $this->ledger = $this->fixture->ledger();
    }

    /**
     * @param array<string, mixed> $more
     */
    private function recordReviewerRow(LedgerEventKind $kind, string $reviewer, array $more = []): void
    {
        $this->append($kind, $more + ['round' => self::ROUND, 'reviewer' => $reviewer, 'role' => 'correctness', 'tier' => 'standard']);
    }

    private function recordReviewerCall(string $reviewer, int $prompt, string $round = self::ROUND): void
    {
        $call = $round.'/'.$reviewer.'/'.$prompt;
        $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => 'big', 'reviewer' => $reviewer]);
        $this->append(LedgerEventKind::UsageRecorded, ['call' => $call, 'phase' => 'settled', 'usages' => [['prompt' => $prompt] + $this->usage()]]);
    }

    /**
     * @return list<string>
     */
    private function modelsOf(string $reviewer): array
    {
        return [...$this->reading()->figuresOfReviewers(self::ROUND, [$reviewer])[$reviewer]->models];
    }

    private function millisecondsOf(string $reviewer): ?int
    {
        return $this->reading()->figuresOfReviewers(self::ROUND, [$reviewer])[$reviewer]->milliseconds;
    }

    /**
     * @param list<WeakReference<TokenUsageRow>> $held
     */
    private function unrelatedUsageSerializer(array &$held): SerializerInterface
    {
        $serializer = self::createStub(SerializerInterface::class);
        $serializer->method('deserialize')->willReturnCallback(
            static function (string $json, string $class) use (&$held): ?UsageSettled {
                if (UsageSettled::class !== $class) {
                    return null;
                }

                $decoded = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
                $call = is_array($decoded) && is_string($decoded['call'] ?? null) ? $decoded['call'] : '';
                self::assertFalse('unrelated-three' === $call && ($held[0] ?? null)?->get() instanceof TokenUsageRow, 'The usage of an unrelated call is still retained.');

                $usage = new TokenUsageRow(null, null, 42, null, null, null, null, null, null, null, null, null, null);
                $held[0] ??= WeakReference::create($usage);

                return new UsageSettled($call, 'settled', [$usage]);
            },
        );

        return $serializer;
    }

    /**
     * @return array<string, mixed>
     */
    private function dropped(string $id): array
    {
        return ['id' => $id, 'severity' => 'P1', 'text' => '`gone` is not defined.', 'file' => 'src/A.php', 'line' => 3, 'reason' => 'none of its 1 quoted code fragments is in the change'];
    }

    /**
     * @return array<string, mixed>
     */
    private function judgeDone(string $round): array
    {
        return ['round' => $round, 'act' => ['F1', 'F3'], 'follow_ups' => ['F2'], 'findings' => [['id' => 'F1', 'severity' => 'P1', 'text' => 'Broken.'], ['id' => 'F2', 'severity' => 'P3', 'text' => 'Later.'], ['id' => 'F3', 'severity' => 'P2', 'text' => 'Untested.']]];
    }

    /**
     * @return list<string>
     */
    private function actIdsOf(string $round): array
    {
        return [...$this->reading()->judgeDoneOf($round)->act ?? []];
    }

    private function recordCall(string $call, ?string $round, string $ending): void
    {
        $started = ['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'model' => 'big'];
        $this->append(LedgerEventKind::UsageRecorded, null === $round ? $started : $started + ['round' => $round]);
        $ended = ['call' => $call, 'phase' => $ending, 'usages' => [$this->usage()]];
        $this->append(LedgerEventKind::UsageRecorded, 'unsettled' === $ending ? $ended + ['failure' => 'RuntimeException'] : $ended);
    }

    // In memory, because thousands of rows written to the database would make the read tests slow; the round's calls sit before and after the others, so neither end of the ledger alone holds them.
    private function ledgerWithHistory(int $otherCalls): Ledger
    {
        $ledger = new DashboardLedger();
        $this->recordCallIn($ledger, 'target-one', self::ROUND);

        for ($call = 0; $call < $otherCalls; ++$call) {
            $this->recordCallIn($ledger, 'unrelated-'.$call, 'history-'.$call);
        }

        $this->recordCallIn($ledger, 'target-two', self::ROUND);

        return $ledger;
    }

    private function assertOnlyTheRoundsOwnRowsWereFetched(ReadCountingLedger $counting): void
    {
        self::assertSame(['whole kind reads' => 0, 'rows' => self::OWN_ROWS], ['whole kind reads' => $counting->wholeKindReads, 'rows' => $counting->rows]);
    }

    // In a ledger of its own, because thousands of rows written to the database would make the memory test slow.
    private function recordCallIn(Ledger $ledger, string $call, string $round): void
    {
        foreach ([['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => 'big', 'reviewer' => 'r1'], ['call' => $call, 'phase' => 'settled', 'usages' => array_fill(0, 5, $this->usage())]] as $payload) {
            self::assertTrue($ledger->append(new LedgerEvent(LedgerEventKind::UsageRecorded, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
        }
    }

    /**
     * @param Closure(): mixed $read
     */
    // Measured from the memory in use just before the read, because only what the read itself holds at its peak is compared.
    private function peakMemoryGrowthOf(Closure $read): int
    {
        gc_collect_cycles();
        memory_reset_peak_usage();
        $before = memory_get_usage();
        $read();

        return memory_get_peak_usage() - $before;
    }

    // Written through the payload classes from what the vendor's extractor read, because a row written by hand could carry a model the vendor never reports.
    private function recordAnswer(string $call, string $tierModel, ?TokenUsageInterface $usage): void
    {
        self::assertNotNull($usage);
        $row = new TokenUsageRow('claude_code.default', $usage->getModel(), $usage->getPromptTokens(), $usage->getCompletionTokens(), $usage->getThinkingTokens(), $usage->getToolTokens(), $usage->getCachedTokens(), $usage->getCacheCreationTokens(), $usage->getCacheReadTokens(), $usage->getTotalTokens(), $usage->getRemainingTokens(), $usage->getRemainingTokensMinute(), $usage->getRemainingTokensMonth());
        $serializer = StoredSerializerFactory::create();

        foreach ([new UsageStarted($call, 'started', 'alpha', Tier::Standard, self::ROUND, $tierModel), new UsageSettled($call, 'settled', [$row])] as $payload) {
            self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::UsageRecorded, $serializer->serialize($payload, JsonEncoder::FORMAT)))->succeeded());
        }
    }

    /**
     * @return list<int>
     */
    private function tokensOf(string $round): array
    {
        $tokens = $this->reading()->tokensOf($round);

        return [$tokens->calls, $tokens->prompt, $tokens->completion, $tokens->total];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    /**
     * @return array<string, mixed>
     */
    // Every key UsageLedger writes, because a row is read back whole through its payload class.
    private function usage(): array
    {
        return ['account' => null, 'model' => 'big', 'prompt' => 100, 'completion' => 20, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => 120, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null];
    }

    private function reading(?Ledger $ledger = null): RoundLedgerReading
    {
        return new RoundLedgerReading($ledger ?? $this->ledger, new LedgerPayloads(StoredSerializerFactory::create()), new ConfiguredPrices(['big' => ['input' => 2.0, 'output' => 10.0, 'cache_read' => 0.2, 'cache_write' => 2.5], 'cheap' => ['input' => 1.0, 'output' => 4.0, 'cache_read' => 0.1, 'cache_write' => 1.25]]));
    }
}
