<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Budget\Infrastructure\ConfiguredPrices;
use Intakt\Core\Dashboard\Infrastructure\LedgerTokens;
use Intakt\Core\Dashboard\Infrastructure\RoundPayloads;
use Intakt\Core\Dashboard\Infrastructure\RoundSpending;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\RoundUsage;
use Intakt\Core\Review\UseCase\ReviewChange\RoundLedgerReading;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Serializer\SerializerInterface;

// On the real ledger, because the pages are read after the id of the last row of the page before, which only a ledger with stable ids keeps.
#[Group('persistence')]
#[CoversClass(RoundSpending::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(RoundLedgerReading::class)]
#[UsesClass(RoundUsage::class)]
#[UsesClass(RoundPayloads::class)]
#[UsesClass(LedgerTokens::class)]
final class RoundSpendingTest extends KernelTestCase
{
    private const string MODEL = 'claude-opus-5-5';

    private const array PRICES = [self::MODEL => ['input' => 5.0, 'output' => 25.0, 'cache_read' => 0.5, 'cache_write' => 6.25]];

    private DoctrineLedger $ledger;

    private RoundLedgerReading $whole;

    public function testARoundWhoseCallsSpanSeveralPagesCostsWhatAWholeReadOfItsUsageCosts(): void
    {
        $this->started('other-call', 'unasked');

        foreach (range(1, 300) as $call) {
            $this->started('call-'.$call, 'asked');
            $this->settled('call-'.$call);
        }

        [$tokens, $cost] = $this->spending()->of(['asked'])['asked'];

        // As read, because a sum taken page by page may differ from the whole sum in the last bits of a float.
        self::assertSame($this->whole->costsIn($this->wholeUsage(), 'asked')->of('asked')->reading(), $cost->reading());
        self::assertEquals([$this->wholeTokensOf('asked'), 300_000], [$tokens, $tokens->prompt]);
    }

    public function testCountingTokensAndCostDeserializesTheStartAndTheEndingOnlyOnceEach(): void
    {
        $this->started('call-1', 'asked');
        $this->settled('call-1');
        $serializer = $this->createMock(SerializerInterface::class);
        $serializer->expects(self::exactly(2))->method('deserialize')->willReturnCallback(StoredSerializerFactory::create()->deserialize(...));
        $payloads = new LedgerPayloads($serializer);
        $costs = new RoundLedgerReading($this->ledger, $payloads, new ConfiguredPrices(self::PRICES));

        [$tokens, $cost] = new RoundSpending($this->ledger, $costs, new RoundPayloads($payloads))->of(['asked'])['asked'];

        self::assertSame([1000, 200, '0.0100 USD'], [$tokens->prompt, $tokens->completion, $cost->reading()]);
    }

    public function testOnlyTheFirstEndingClosesAnOpenCallOnTheProjectCard(): void
    {
        $this->started('call-1', 'asked');
        $this->settled('call-1');
        $this->settled('call-1');

        [$tokens, $cost] = $this->spending()->of(['asked'])['asked'];

        self::assertSame([1000, '0.0100 USD'], [$tokens->prompt, $cost->reading()]);
    }

    public function testARoundNotAskedForIsNotCounted(): void
    {
        $this->started('call-1', 'asked');
        $this->settled('call-1');
        $this->started('call-2', 'unasked');
        $this->settled('call-2');

        self::assertSame(['asked'], array_keys($this->spending()->of(['asked'])));
    }

    public function testACallStillOpenAfterTheLastPageIsCountedAsAWholeReadCountsIt(): void
    {
        $this->started('call-1', 'asked');

        [, $cost] = $this->spending()->of(['asked'])['asked'];

        self::assertSame($this->whole->costsIn($this->wholeUsage(), 'asked')->of('asked')->reading(), $cost->reading());
    }

    // Because the calls cut off before their ending gather over an install's life, and pricing them all at once after the last page outgrew the memory a page is read in.
    public function testCallsCutOffOverManyPagesArePricedAsAWholeReadPricesThemWithoutPricingMoreThanAPageAtOnce(): void
    {
        $this->started('call-0', 'asked');
        $this->settled('call-0');

        foreach (range(1, 1200) as $call) {
            $this->started('cut-'.$call, 'asked', 0 === $call % 2 ? self::MODEL : 'unpriced-model');
        }

        $costs = new RowCountingRoundCosts($this->whole);
        [$tokens, $cost] = new RoundSpending($this->ledger, $costs, $this->payloads())->of(['asked'])['asked'];

        self::assertSame($this->whole->costsIn($this->wholeUsage(), 'asked')->of('asked')->reading(), $cost->reading());
        self::assertEquals($this->wholeTokensOf('asked'), $tokens);
        self::assertLessThanOrEqual(500, $costs->mostRows);
    }

    public function testAUsageRowThatIsNoJsonIsSkippedForTheReadableOnes(): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::UsageRecorded, '{not json'))->succeeded());
        $this->started('call-1', 'asked');
        $this->settled('call-1');

        self::assertSame(1000, $this->spending()->of(['asked'])['asked'][0]->prompt);
    }

    protected function setUp(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        EmptyDatabase::rowsIn(self::getContainer());
        $this->ledger = new DoctrineLedger($registry, new MockClock('2026-12-19T10:00:00+00:00'));
        $this->whole = new RoundLedgerReading($this->ledger, new LedgerPayloads(StoredSerializerFactory::create()), new ConfiguredPrices(self::PRICES));
    }

    private function started(string $call, string $round, string $model = self::MODEL): void
    {
        $this->append(['call' => $call, 'phase' => 'started', 'project' => 'alpha', 'tier' => 'standard', 'round' => $round, 'model' => $model]);
    }

    private function settled(string $call): void
    {
        $this->append(['call' => $call, 'phase' => 'settled', 'usages' => [['account' => null, 'model' => self::MODEL, 'prompt' => 1000, 'completion' => 200, 'thinking' => null, 'tool' => null, 'cached' => null, 'cache_creation' => null, 'cache_read' => null, 'total' => 1200, 'remaining' => null, 'remaining_minute' => null, 'remaining_month' => null]]]);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(array $payload): void
    {
        self::assertTrue($this->ledger->append(new LedgerEvent(LedgerEventKind::UsageRecorded, json_encode($payload, JSON_THROW_ON_ERROR)))->succeeded());
    }

    private function spending(): RoundSpending
    {
        return new RoundSpending($this->ledger, $this->whole, $this->payloads());
    }

    private function wholeUsage(): RoundUsage
    {
        return $this->payloads()->usageIn(iterator_to_array($this->ledger->readOfKind(LedgerEventKind::UsageRecorded), false));
    }

    private function wholeTokensOf(string $round): TokenFigures
    {
        $tokens = new LedgerTokens();
        $payloads = $this->payloads();

        foreach ($this->ledger->readOfKind(LedgerEventKind::UsageRecorded) as $row) {
            $usage = $payloads->usageOf($row);

            if (null !== $usage) {
                $tokens->add($usage);
            }
        }

        return $tokens->ofRound($round);
    }

    private function payloads(): RoundPayloads
    {
        return new RoundPayloads(new LedgerPayloads(StoredSerializerFactory::create()));
    }
}
