<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\UseCase\SizeTask;

use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Infrastructure\ConfiguredAccounts;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Build\Contract\ReadinessGap;
use Intakt\Core\Build\Contract\SizeTier;
use Intakt\Core\Build\Contract\SizingRequest;
use Intakt\Core\Build\Contract\SizingVerdict;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Infrastructure\SizingAgent;
use Intakt\Core\Build\Infrastructure\SizingPrompt;
use Intakt\Core\Build\UseCase\BuildTask\BuildRun;
use Intakt\Core\Build\UseCase\BuildTask\ParkedTasks;
use Intakt\Core\Build\UseCase\SizeTask\EligibleTasks;
use Intakt\Core\Build\UseCase\SizeTask\SizeTask;
use Intakt\Core\Build\UseCase\SizeTask\SizingOutcome;
use Intakt\Core\Build\UseCase\SizeTask\SizingRecords;
use Intakt\Core\Build\UseCase\SizeTask\SplitThreshold;
use Intakt\Core\Ledger\Contract\AppendResult;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Infrastructure\DoctrineLedger;
use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\UntrustedSource;
use Intakt\Core\Watcher\Contract\EligibilityLabels;
use Intakt\Core\Watcher\Contract\ProjectEligibilityLabel;
use Intakt\Plugin\GitHubForge\Contract\IssueHistory;
use Intakt\Plugin\GitHubForge\Contract\IssueLabels;
use Intakt\Plugin\GitHubForge\Contract\LabelApplication;
use Intakt\Plugin\GitHubForge\Contract\ListedIssue;
use Intakt\Plugin\SymfonyAiVendor\Contract\UsageStarted;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\SymfonyAiSizingVendor;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\TierRoutedPlatform;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageLedger;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\UsageReservation;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\VendorAccountLimit;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Ai\Infrastructure\NoCooldowns;
use Intakt\Tests\Core\Review\Contract\ScriptedReviewer;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\PlatformInterface;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Semaphore\SemaphoreFactory;
use Symfony\Component\Semaphore\Store\LockStore;

// The whole path of one sample task with the real vendor, agent and parking over a scripted platform, so the verdict and its record show together.
#[CoversClass(SizeTask::class)]
#[CoversClass(SplitThreshold::class)]
#[UsesClass(SymfonyAiSizingVendor::class)]
#[UsesClass(SizingAgent::class)]
#[UsesClass(SizingPrompt::class)]
#[UsesClass(SizingVerdict::class)]
#[UsesClass(SizingRequest::class)]
#[UsesClass(SizingOutcome::class)]
#[UsesClass(SizeTier::class)]
#[UsesClass(ReadinessGap::class)]
#[UsesClass(BuildQuestion::class)]
#[UsesClass(BuildRun::class)]
#[UsesClass(ParkedTasks::class)]
#[UsesClass(Fence::class)]
#[UsesClass(UntrustedSource::class)]
#[UsesClass(Tier::class)]
#[UsesClass(Provider::class)]
#[UsesClass(ConfiguredTierResolver::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(TierPlatform::class)]
#[UsesClass(TierRoutedPlatform::class)]
#[UsesClass(UsageLedger::class)]
#[UsesClass(UsageStarted::class)]
#[UsesClass(UsageReservation::class)]
#[UsesClass(VendorAccountLimit::class)]
#[UsesClass(LedgerEvent::class)]
#[UsesClass(LedgerEventKind::class)]
#[UsesClass(AppendResult::class)]
#[UsesClass(DoctrineLedger::class)]
#[UsesClass(RecordedEvent::class)]
#[UsesClass(RecordedEvents::class)]
#[UsesClass(Mentions::class)]
#[UsesClass(EligibleTasks::class)]
#[UsesClass(SizingRecords::class)]
#[UsesClass(EligibilityLabels::class)]
#[UsesClass(ProjectEligibilityLabel::class)]
#[UsesClass(ListedIssue::class)]
#[UsesClass(IssueHistory::class)]
#[UsesClass(IssueLabels::class)]
#[UsesClass(LabelApplication::class)]
final class SizingASampleTaskTest extends KernelTestCase
{
    private const array PARTS = [
        'Read the cart | done-when: /cart lists the items | verify: bin/check --fast | files: src/Cart.php | depends on: none',
        'Show the total | done-when: /cart shows the total | verify: bin/check --fast | files: src/Total.php | depends on: part 1',
    ];

    public function testASampleTaskIsSizedAndItsVerdictAndTokensAreRecordedAgainstIt(): void
    {
        $ledger = new InMemoryLedger();

        $outcome = $this->sizing(new SizingFixture(self::createStub(ManagerRegistry::class), $ledger, 12), '{"ready":true,"missing":[],"size":"medium","estimated_lines":180,"reason":"One change.","parts":[]}')->run('sample', 12);

        self::assertSame(SizingOutcome::Ready, $outcome);
        self::assertSame(
            [['usage_recorded', 'started', '12'], ['usage_recorded', 'settled', null], ['task_sized', null, '12']],
            array_map(static fn (LedgerEventKind $kind, array $payload): array => [$kind->value, $payload['phase'] ?? null, $payload['task'] ?? null], $ledger->kinds(), $ledger->payloads()),
        );
        self::assertSame(['outcome' => 'ready', 'missing' => [], 'size' => 'medium', 'estimated_lines' => 180], array_intersect_key($ledger->payloads()[2], array_flip(['outcome', 'missing', 'size', 'estimated_lines'])));
    }

    public function testASampleTaskWithoutAnAcceptanceConditionIsParkedAndItsVerdictRecorded(): void
    {
        $ledger = new InMemoryLedger();
        $fixture = new SizingFixture(self::createStub(ManagerRegistry::class), $ledger, 12);

        $outcome = $this->sizing($fixture, '{"ready":false,"missing":["acceptance_condition"],"size":"small","estimated_lines":25,"reason":"No done condition.","parts":[]}')->run('sample', 12);

        self::assertSame(SizingOutcome::Parked, $outcome);
        self::assertSame(['sample:12'], $fixture->parked->fetchFirstColumn("SELECT project || ':' || task FROM build_parked_task"));
        self::assertSame([['sample', 12, "This task is not ready to build. It lacks: an acceptance condition.\n\n- Add the missing items to the task\n- Close the task"]], $fixture->comments->posted);
        $record = array_last($ledger->payloads());
        self::assertSame(['parked', ['acceptance_condition']], [$record['outcome'] ?? null, $record['missing'] ?? null]);
    }

    // On the persistent ledger, so the order and the payloads are the ones the database keeps and reads back.
    #[Group('persistence')]
    public function testASampleTaskOfTheSplitSizeIsSplitAndItsPlanPartsAndTokensAreRecorded(): void
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        EmptyDatabase::rowsIn(self::getContainer());
        $ledger = new DoctrineLedger($registry, new MockClock('2026-11-28 12:00:00 UTC'));
        $fixture = new SizingFixture($registry, new InMemoryLedger(), 12, $ledger);
        $parts = self::PARTS;

        $outcome = $this->sizing($fixture, '{"ready":true,"missing":[],"size":"split","estimated_lines":900,"reason":"Two changes.","parts":'.json_encode(array_map(static fn (string $line): array => ['line' => $line], $parts), JSON_THROW_ON_ERROR).'}')->run('sample', 12);

        self::assertSame(SizingOutcome::Split, $outcome);
        $records = array_map(static fn (RecordedEvent $recorded): array => [$recorded->event->kind->value, self::payloadOf($recorded)], [...$ledger->readInOrder()]);
        self::assertSame(['usage_recorded', 'usage_recorded', 'task_split_planned', 'part_issue_created', 'part_issue_created', 'task_split'], array_column($records, 0));
        self::assertSame(['started', '12'], [$records[0][1]['phase'] ?? null, $records[0][1]['task'] ?? null]);
        self::assertSame(['project' => 'sample', 'task' => '12', 'size' => 'split', 'estimated_lines' => 900, 'parts' => $parts, 'labels' => ['ready']], array_diff_key($records[2][1], ['text' => true, 'run' => true]));
        self::assertSame(['project' => 'sample', 'task' => '12', 'parts' => [100, 101]], array_diff_key($records[5][1], ['run' => true]));
        self::assertSame([['project' => 'sample', 'issue' => 100], ['project' => 'sample', 'issue' => 101]], [$records[3][1], $records[4][1]]);
        self::assertSame([[100, 'Read the cart', ['ready']], [101, 'Show the total', ['ready']]], array_map(static fn (array $part): array => [$part['number'], $part['title'], $part['labels']], $fixture->parts->filed));
        self::assertStringEndsWith('Waits for #100', $fixture->parts->filed[1]['body']);
        self::assertSame([['sample', 12, 'This task was split into #100, #101. It stays open as their umbrella.']], $fixture->comments->posted);
    }

    /**
     * @return iterable<string, array{array<string, int>, list<string>, int, string}>
     */
    public static function splitTiers(): iterable
    {
        yield 'the measured default' => [[], ['first', 'second'], SplitThreshold::DEFAULT_LINES, 'large'];
        yield 'a project override' => [['sample' => 850], ['first', 'second'], 850, 'large'];
        yield 'the lower tier of a one-account pool' => [['sample' => 850], ['only'], SplitThreshold::SMALL_POOL_LINES, 'medium'];
    }

    // On the persistent ledger with scripted answers, so a sizing at each tier reads back from the database as kept whole one line below it and split at it.
    /**
     * @param array<string, int> $splitLines
     * @param list<string>       $accounts
     */
    #[DataProvider('splitTiers')]
    #[Group('persistence')]
    public function testASampleTaskIsKeptWholeOneLineBelowItsSplitTierAndSplitAtIt(array $splitLines, array $accounts, int $tier, string $size): void
    {
        $below = $this->sizedOnTheDatabase($splitLines, $accounts, $this->answer($size, $tier - 1));
        $at = $this->sizedOnTheDatabase($splitLines, $accounts, $this->answer($size, $tier), $this->answer('split', $tier));

        self::assertSame([SizingOutcome::Ready, ['task_sized', 'ready', $tier - 1]], $below);
        self::assertSame([SizingOutcome::Split, ['task_split', null, null]], $at);
    }

    /**
     * @param array<string, int> $splitLines
     * @param list<string>       $accounts
     *
     * @return array{SizingOutcome, array{string, mixed, mixed}}
     */
    private function sizedOnTheDatabase(array $splitLines, array $accounts, string ...$answers): array
    {
        $registry = self::getContainer()->get('doctrine');
        self::assertInstanceOf(ManagerRegistry::class, $registry);
        EmptyDatabase::rowsIn(self::getContainer());
        $ledger = new DoctrineLedger($registry, new MockClock('2026-11-28 12:00:00 UTC'));
        $fixture = new SizingFixture($registry, new InMemoryLedger(), 12, $ledger, new ConfiguredAccounts(['anthropic' => $accounts]), $splitLines);

        $outcome = $this->sizing($fixture, ...$answers)->run('sample', 12);

        $last = array_last([...$ledger->readInOrder()]);
        self::assertInstanceOf(RecordedEvent::class, $last);
        $payload = self::payloadOf($last);

        return [$outcome, [$last->event->kind->value, $payload['outcome'] ?? null, $payload['estimated_lines'] ?? null]];
    }

    private function answer(string $size, int $lines): string
    {
        $parts = 'split' === $size ? array_map(static fn (string $line): array => ['line' => $line], self::PARTS) : [];

        return json_encode(['ready' => true, 'missing' => [], 'size' => $size, 'estimated_lines' => $lines, 'reason' => 'One change.', 'parts' => $parts], JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<mixed>
     */
    private static function payloadOf(RecordedEvent $recorded): array
    {
        $payload = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);

        return $payload;
    }

    // Each call takes the next answer and the last one repeats, so a test scripts the first answer and the one asked for parts.
    private function sizing(SizingFixture $fixture, string ...$answers): SizeTask
    {
        $resolver = new ConfiguredTierResolver(['sample' => ['tiers' => ['standard' => ['provider' => 'anthropic', 'model' => 'middle']]]], []);
        $platform = MockPlatformFactory::createPlatform(static function () use (&$answers): string {
            return count($answers) > 1 ? array_shift($answers) : $answers[0];
        }, eventDispatcher: ScriptedReviewer::in(self::getContainer())->dispatcher);
        $platforms = new ServiceLocator([Provider::Anthropic->value => static fn (): PlatformInterface => $platform]);
        $usage = new UsageLedger($fixture->kept, new MockClock('2026-11-28 12:00:00 UTC'), new NullLogger(), StoredSerializerFactory::create());
        $limit = new VendorAccountLimit(new SemaphoreFactory(new LockStore(new LockFactory(new InMemoryStore()))), 1);

        return $fixture->sizing(new SymfonyAiSizingVendor(new TierPlatform($resolver, $platforms, new NoCooldowns(), new NullLogger(), new MockClock()), new SizingAgent(new SizingPrompt(new Fence())), $usage, $limit));
    }
}
