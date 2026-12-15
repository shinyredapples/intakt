<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\ReplayDay;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Infrastructure\ConfiguredAccounts;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Budget\Domain\ActiveCeilingOverrides;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingOverrideRecord;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\DecisionReadings;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Domain\NoCeilingOverrides;
use Intakt\Core\Budget\Domain\OutageWatch;
use Intakt\Core\Budget\Domain\PoolPace;
use Intakt\Core\Budget\Domain\UsageReadingsStayedAway;
use Intakt\Core\Budget\Domain\WindowReadingRecord;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineCeilingOverrides;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Core\Budget\Infrastructure\DoctrineOutageNotices;
use Intakt\Core\Budget\UseCase\ReplayDay\DayReplay;
use Intakt\Core\Budget\UseCase\ReplayDay\ReplayDayCommand;
use Intakt\Core\Budget\UseCase\ReplayDay\RolledBackReplay;
use Intakt\Core\Budget\UseCase\ReplayDay\ScriptedStep;
use Intakt\Core\Budget\UseCase\ReplayDay\ScriptHoldsNoStep;
use Intakt\Core\Budget\UseCase\ReplayDay\ScriptLineNotUnderstood;
use Intakt\Core\Watchdog\Contract\Halts;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\PicksInMemory;
use Intakt\Tests\Support\ConsoleDisplay;
use Intakt\Tests\Support\KernelTestCase;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\BlockingStoreInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Through the kernel and the Doctrine stores, because the evidence of the guard is this command on a running install.
#[Group('persistence')]
#[CoversClass(ReplayDayCommand::class)]
#[CoversClass(RolledBackReplay::class)]
#[UsesClass(ConsoleDisplay::class)]
#[UsesClass(OutageWatch::class)]
#[UsesClass(UsageReadingsStayedAway::class)]
#[UsesClass(DayReplay::class)]
#[UsesClass(ScriptedStep::class)]
#[UsesClass(ScriptLineNotUnderstood::class)]
#[UsesClass(ScriptHoldsNoStep::class)]
#[UsesClass(BudgetGuard::class)]
#[UsesClass(CeilingStartGuard::class)]
#[UsesClass(MeasuredRoomRanking::class)]
#[UsesClass(AccountReadingLock::class)]
#[UsesClass(DoctrineHolds::class)]
#[UsesClass(DoctrineMeasuredUse::class)]
#[UsesClass(DoctrineOutageNotices::class)]
#[UsesClass(DoctrineCeilingOverrides::class)]
#[UsesClass(CeilingOverrideRecord::class)]
#[UsesClass(ActiveCeilingOverrides::class)]
#[UsesClass(DecisionReadings::class)]
#[UsesClass(PoolPace::class)]
#[UsesClass(ConfiguredAccounts::class)]
final class ReplayDayCommandTest extends KernelTestCase
{
    private CommandTester $command;

    public function testTheScriptedDayPrintsEachDecisionOfTheGuardAndEachOutageNoticeOnce(): void
    {
        $this->command->execute(['script' => __DIR__.'/scripted-day.txt']);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:00 read claude_code.main five-hour 20 2026-11-02T13:00: recorded',
            '2026-11-02T08:00 read claude_code.main weekly 10 2026-11-08T08:00: recorded',
            '2026-11-02T08:00 read claude_code.team five-hour 5 2026-11-02T13:00: recorded',
            '2026-11-02T08:00 read claude_code.team weekly 5 2026-11-08T08:00: recorded',
            '2026-11-02T08:00 start claude_code.main 0: start',
            '2026-11-02T08:01 start claude_code.main 1: start',
            '2026-11-02T09:00 limit claude_code.main 2026-11-02T13:00: recorded',
            '2026-11-02T09:00 start claude_code.main 0: cooling-down',
            '2026-11-02T09:00 start claude_code.team 0: start',
            '2026-11-02T09:00 merge: start',
            '2026-11-02T09:05 limit claude_code.team 2026-11-01T13:00: reset-already-passed',
            '2026-11-02T09:05 limit claude_code.team 2026-11-10T13:00: reset-beyond-window',
            '2026-11-02T09:05 start claude_code.team 0: start',
            '2026-11-02T10:00 hold budget-back-off 2026-11-02T10:20: held',
            '2026-11-02T10:00 start claude_code.team 0: budget-backed-off',
            '2026-11-02T10:00 merge: start',
            '2026-11-02T10:20 hold failure-back-off 2026-11-02T10:30: held',
            '2026-11-02T10:20 start claude_code.team 0: failure-backed-off',
            '2026-11-02T10:20 merge: failure-backed-off',
            '2026-11-02T10:30 start claude_code.team 0: start',
            '2026-11-02T11:00 hold pause 2026-11-02T12:00: held',
            '[warning] No usage of account claude_code.team has been read since 2026-11-02T08:00:00+00:00, so only one call at a time runs on it.',
            '2026-11-02T11:00 start claude_code.team 0: paused',
            '2026-11-02T11:00 merge: start',
            '2026-11-02T11:30 hold drain 2026-11-02T11:45: held',
            '2026-11-02T11:30 start claude_code.team 0: draining',
            '2026-11-02T11:30 merge: draining',
            '2026-11-02T11:45 merge: start',
            '2026-11-02T12:00 start claude_code.team 0: start',
            '2026-11-02T12:00 start claude_code.team 1: no-trusted-reading',
            '2026-11-02T12:10 read claude_code.team five-hour 30 2026-11-02T13:00: recorded',
            '2026-11-02T12:10 read claude_code.team weekly 8 2026-11-08T08:00: recorded',
            '2026-11-02T12:10 start claude_code.team 1: start',
            '[warning] No usage of account claude_code.main has been read since 2026-11-02T08:00:00+00:00, so only one call at a time runs on it.',
            '2026-11-02T13:00 start claude_code.main 0: start',
            '2026-11-02T13:05 read claude_code.main five-hour 91 2026-11-02T18:00: recorded',
            '2026-11-02T13:05 start claude_code.main 0: at-ceiling',
            '[warning] No usage of account claude_code.team has been read since 2026-11-02T12:10:00+00:00, so only one call at a time runs on it.',
            '2026-11-02T15:10 start claude_code.team 0: start',
            '2026-11-02T16:00 start claude_code.team 0: start',
        ], $this->linesOf($this->command->getDisplay()));
    }

    public function testARankStepPrintsTheAccountsInTheOrderOfTheirMeasuredRoomAndEachLeftOutAccountsCause(): void
    {
        $this->command->execute(['script' => __DIR__.'/ranked-day.txt']);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:00 rank claude_code.main claude_code.team: ranked claude_code.team; left out claude_code.main weekly-ceiling until 2026-11-04T08:00',
            '2026-11-02T08:00 rank anthropic.key claude_code.team: ranked claude_code.team, anthropic.key; left out none',
            '2026-11-02T08:00 rank claude_code.spare claude_code.team: ranked claude_code.team, claude_code.spare; left out none',
            '2026-11-02T08:10 rank claude_code.spare claude_code.team: ranked claude_code.spare; left out claude_code.team short-window-ceiling until 2026-11-02T11:00',
            '2026-11-02T08:20 rank claude_code.main claude_code.team claude_code.spare: ranked none; left out claude_code.main weekly-ceiling until 2026-11-04T08:00, claude_code.team short-window-ceiling until 2026-11-02T11:00, claude_code.spare short-window-ceiling until 2026-11-02T12:00',
            '2026-11-02T09:00 rank claude_code.main claude_code.team claude_code.spare: ranked claude_code.spare, claude_code.main; left out claude_code.team cooling-down until 2026-11-02T10:00',
        ], array_values(array_filter($this->linesOf($this->command->getDisplay()), static fn (string $line): bool => str_contains($line, ' rank '))));
    }

    public function testASingleAccountIsHeldUntilTheReleaseItsRankStepReportsAndStartsThen(): void
    {
        $this->command->execute(['script' => __DIR__.'/single-account-pace.txt']);

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:00 rank claude_code.main: ranked none; left out claude_code.main short-window-ceiling until 2026-11-02T08:10',
            '2026-11-02T08:09 start claude_code.main 0: at-ceiling',
            '2026-11-02T08:10 start claude_code.main 0: start',
            '2026-11-02T09:40 rank claude_code.main: ranked none; left out claude_code.main weekly-ceiling until 2026-11-04T07:10',
            '2026-11-02T10:40 start claude_code.main 0: at-ceiling',
            '2026-11-04T07:09 start claude_code.main 0: at-ceiling',
            '2026-11-04T07:10 start claude_code.main 0: start',
        ], array_values(array_filter($this->linesOf($this->command->getDisplay()), static fn (string $line): bool => str_contains($line, ' rank ') || str_contains($line, ' start '))));
    }

    public function testAReplayAppliesTheOwnersStoredCeilingUntilItsExpiryAndTheConfiguredOneFromThen(): void
    {
        $overrides = self::getContainer()->get(DoctrineCeilingOverrides::class);
        self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
        $overrides->record(new CeilingOverrideRecord(new Account(Provider::ClaudeCode, 'main'), UsageWindow::FiveHour, 95.0, new DateTimeImmutable('2026-11-02T08:20:00Z'), new DateTimeImmutable('2026-11-02T07:00:00Z')));

        $this->executeScript(implode("\n", [
            '2026-11-02T08:00 read claude_code.main five-hour 92 2026-11-02T13:00',
            '2026-11-02T08:00 read claude_code.main weekly 10 2026-11-08T08:00',
            '2026-11-02T08:19 start claude_code.main 0',
            '2026-11-02T08:19 rank claude_code.main',
            '2026-11-02T08:20 start claude_code.main 0',
            '2026-11-02T08:20 rank claude_code.main',
        ])."\n");

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:19 start claude_code.main 0: start',
            '2026-11-02T08:19 rank claude_code.main: ranked claude_code.main; left out none',
            '2026-11-02T08:20 start claude_code.main 0: at-ceiling',
            '2026-11-02T08:20 rank claude_code.main: ranked none; left out claude_code.main short-window-ceiling until 2026-11-02T13:00',
        ], array_values(array_filter($this->linesOf($this->command->getDisplay()), static fn (string $line): bool => str_contains($line, ' start ') || str_contains($line, ' rank '))));
    }

    public function testAReplayStepBeforeTheOwnersPlacementUsesTheConfiguredCeilingAndOneFromItUsesTheOverride(): void
    {
        $overrides = self::getContainer()->get(DoctrineCeilingOverrides::class);
        self::assertInstanceOf(DoctrineCeilingOverrides::class, $overrides);
        $overrides->record(new CeilingOverrideRecord(new Account(Provider::ClaudeCode, 'main'), UsageWindow::FiveHour, 95.0, new DateTimeImmutable('2026-11-02T11:00:00Z'), new DateTimeImmutable('2026-11-02T08:10:00Z')));

        $this->executeScript(implode("\n", [
            '2026-11-02T08:00 read claude_code.main five-hour 92 2026-11-02T13:00',
            '2026-11-02T08:00 read claude_code.main weekly 10 2026-11-08T08:00',
            '2026-11-02T08:09 start claude_code.main 0',
            '2026-11-02T08:09 rank claude_code.main',
            '2026-11-02T08:10 start claude_code.main 0',
            '2026-11-02T08:10 rank claude_code.main',
        ])."\n");

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:09 start claude_code.main 0: at-ceiling',
            '2026-11-02T08:09 rank claude_code.main: ranked none; left out claude_code.main short-window-ceiling until 2026-11-02T13:00',
            '2026-11-02T08:10 start claude_code.main 0: start',
            '2026-11-02T08:10 rank claude_code.main: ranked claude_code.main; left out none',
        ], array_values(array_filter($this->linesOf($this->command->getDisplay()), static fn (string $line): bool => str_contains($line, ' start ') || str_contains($line, ' rank '))));
    }

    public function testAReplayLeavesNoReadingHoldOrNoticeOnTheInstall(): void
    {
        $this->command->execute(['script' => __DIR__.'/scripted-day.txt']);

        $connection = self::getContainer()->get('doctrine.dbal.default_connection');
        self::assertInstanceOf(Connection::class, $connection);
        foreach (['budget_window_reading', 'budget_account_cooldown', 'budget_shared_hold', 'budget_outage_notice'] as $table) {
            self::assertEquals(0, $connection->fetchOne('SELECT COUNT(*) FROM '.$table), $table);
        }
    }

    public function testAMissingScriptFailsWithoutAReplay(): void
    {
        $this->command->execute(['script' => __DIR__.'/no-such-day.txt']);

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertThat($this->command->getDisplay(), ConsoleDisplay::shows(__DIR__.'/no-such-day.txt'));
    }

    public function testALineNotUnderstoodStopsTheReplayWithItsRule(): void
    {
        $this->executeScript("2026-11-02T08:00 merge\n2026-11-02T08:05 start claude_code.main many\n2026-11-02T08:10 merge\n");

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        $display = $this->command->getDisplay();
        self::assertStringContainsString('2026-11-02T08:00 merge: start', $display);
        self::assertStringContainsString('whole number', $display);
        self::assertStringNotContainsString('08:10', $display);
    }

    public function testAStepBeforeThePreviousOneStopsTheReplayWithItsRule(): void
    {
        $this->executeScript("2026-11-02T08:00 merge\n2026-11-02T07:59 merge\n");

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        $display = $this->command->getDisplay();
        self::assertStringContainsString('2026-11-02T08:00 merge: start', $display);
        self::assertStringContainsString('in time order', $display);
    }

    public function testTheClockAdvancesToEachStepsMoment(): void
    {
        $this->executeScript("2026-11-02T08:00 limit claude_code.main 2026-11-02T09:00\n2026-11-02T08:59 start claude_code.main 0\n2026-11-02T09:00 start claude_code.main 0\n");

        $this->command->assertCommandIsSuccessful();
        self::assertSame([
            '2026-11-02T08:00 limit claude_code.main 2026-11-02T09:00: recorded',
            '2026-11-02T08:59 start claude_code.main 0: cooling-down',
            '2026-11-02T09:00 start claude_code.main 0: start',
        ], $this->linesOf($this->command->getDisplay()));
    }

    public function testAScriptWithoutAStepIsRefusedWithItsRule(): void
    {
        $this->executeScript("# only a comment\n\n");

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertStringContainsString('The script holds no step.', $this->command->getDisplay());
    }

    public function testAUsedPercentTooLargeToBeAReadingIsRefused(): void
    {
        $this->executeScript("2026-11-02T08:00 read claude_code.main five-hour 1e999 2026-11-02T13:00\n");

        self::assertSame(Command::FAILURE, $this->command->getStatusCode());
        self::assertStringContainsString('A measured use of INF percent is not a reading.', $this->command->getDisplay());
    }

    public function testAnUnexpectedInvalidArgumentExceptionPassesThroughTheCommand(): void
    {
        $replay = self::getContainer()->get(RolledBackReplay::class);
        self::assertInstanceOf(RolledBackReplay::class, $replay);
        $files = self::createStub(Filesystem::class);
        $files->method('readFile')->willThrowException(new InvalidArgumentException('a bug in reading'));
        $io = new SymfonyStyle(new ArrayInput([]), new BufferedOutput());

        $this->expectExceptionObject(new InvalidArgumentException('a bug in reading'));

        new ReplayDayCommand($replay, $files)($io, 'day.txt');
    }

    // The replay holds the database's write lock until it rolls back, so waiting for an account lock another worker's reading holds while it waits for the database would block both.
    public function testTheReplayNeverWaitsForTheSharedAccountLockWhileItHoldsTheDatabaseWriteLock(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $waits = 0;
        $store = self::createStub(BlockingStoreInterface::class);
        $store->method('waitAndSave')->willReturnCallback(static function () use (&$waits): void {
            ++$waits;
        });
        $replay = new RolledBackReplay($entities, new LockFactory($store), ['five-hour' => 90.0, 'weekly' => 90.0], self::createStub(Halts::class), new PicksInMemory(), new NoCeilingOverrides(), new ConfiguredAccounts([]));

        $replay->replay([
            ScriptedStep::parse('2026-11-02T08:00 read claude_code.probe five-hour 12 2026-11-02T13:00'),
            ScriptedStep::parse('2026-11-02T12:00 start claude_code.probe 0'),
        ], new NullLogger(), static function (string $line): void {});

        self::assertSame(0, $waits);
    }

    // At 08:00 main is 15 points ahead of its pace of 45 and team 20 behind its pace of 30, so the pool is behind and 82% starts; team at 29 puts the mean 7 points ahead and the short ceiling drops to about 75.9.
    public function testAReplayPacesTheWeekOverTheConfiguredPool(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $replay = new RolledBackReplay($entities, new LockFactory(new InMemoryStore()), ['five-hour' => 90.0, 'weekly' => 90.0], self::createStub(Halts::class), new PicksInMemory(), new NoCeilingOverrides(), new ConfiguredAccounts(['claude_code' => ['main', 'team']]));
        $lines = [];

        $replay->replay(array_map(ScriptedStep::parse(...), [
            '2026-11-02T08:00 read claude_code.main five-hour 82 2026-11-02T13:00',
            '2026-11-02T08:00 read claude_code.main weekly 60 2026-11-06T01:00',
            '2026-11-02T08:00 read claude_code.team weekly 10 2026-11-07T05:00',
            '2026-11-02T08:00 start claude_code.main 0',
            '2026-11-02T08:01 read claude_code.team weekly 29 2026-11-07T05:00',
            '2026-11-02T08:01 start claude_code.main 0',
        ]), new NullLogger(), static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['2026-11-02T08:00 start claude_code.main 0: start', '2026-11-02T08:01 start claude_code.main 0: at-ceiling'], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, ' start '))));
    }

    // The 10:00 peer reading is stored before the 08:00 decision, as a replay of an earlier moment over a later install sees it; it would put the pool 25 points ahead of its pace.
    public function testAReplayDecisionIgnoresAPeerWeekReadingTakenAfterItsMoment(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $entities->persist(new WindowReadingRecord(new WindowReading(new Account(Provider::ClaudeCode, 'team'), UsageWindow::Weekly, new Usage(80.0, new DateTimeImmutable('2026-11-07T05:00'))), new DateTimeImmutable('2026-11-02T10:00')));
        $entities->flush();
        $replay = new RolledBackReplay($entities, new LockFactory(new InMemoryStore()), ['five-hour' => 90.0, 'weekly' => 90.0], self::createStub(Halts::class), new PicksInMemory(), new NoCeilingOverrides(), new ConfiguredAccounts(['claude_code' => ['main', 'team']]));
        $lines = [];

        $replay->replay(array_map(ScriptedStep::parse(...), [
            '2026-11-02T08:00 read claude_code.main five-hour 50 2026-11-02T13:00',
            '2026-11-02T08:00 read claude_code.main weekly 10 2026-11-08T08:00',
            '2026-11-02T08:00 start claude_code.main 0',
        ]), new NullLogger(), static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame(['2026-11-02T08:00 start claude_code.main 0: start'], array_values(array_filter($lines, static fn (string $line): bool => str_contains($line, ' start '))));
    }

    // A replay's clock stands at the replayed moment, so a week reading of even one second later did not exist yet; one at the moment itself did and puts the pool ahead of its pace.
    #[DataProvider('weekReadingsAroundTheDecision')]
    public function testAReplayDecisionCountsOnlyWeekReadingsTakenUpToItsMoment(string $owner, string $takenAt, string $decision): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        $moment = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $takenAt, new DateTimeZone('UTC'));
        self::assertInstanceOf(DateTimeImmutable::class, $moment);
        $entities->persist(new WindowReadingRecord(new WindowReading(new Account(Provider::ClaudeCode, $owner), UsageWindow::Weekly, new Usage(80.0, new DateTimeImmutable('2026-11-07T05:00Z'))), $moment));
        $entities->flush();
        $replay = new RolledBackReplay($entities, new LockFactory(new InMemoryStore()), ['five-hour' => 90.0, 'weekly' => 90.0], self::createStub(Halts::class), new PicksInMemory(), new NoCeilingOverrides(), new ConfiguredAccounts(['claude_code' => ['main', 'team']]));
        $lines = [];

        $replay->replay(array_map(ScriptedStep::parse(...), [
            '2026-11-02T08:00 read claude_code.main five-hour 70 2026-11-02T13:00',
            '2026-11-02T08:00 start claude_code.main 0',
        ]), new NullLogger(), static function (string $line) use (&$lines): void {
            $lines[] = $line;
        });

        self::assertSame('2026-11-02T08:00 start claude_code.main 0: '.$decision, array_last($lines));
    }

    /**
     * @return iterable<string, array{string, string, string}>
     */
    public static function weekReadingsAroundTheDecision(): iterable
    {
        yield 'a peer reading at the moment' => ['team', '2026-11-02T08:00:00Z', 'at-ceiling'];
        yield 'a peer reading one second later' => ['team', '2026-11-02T08:00:01Z', 'start'];
        yield 'an own reading five seconds later' => ['main', '2026-11-02T08:00:05Z', 'start'];
        yield 'a peer reading six seconds later' => ['team', '2026-11-02T08:00:06Z', 'start'];
    }

    protected function setUp(): void
    {
        $entities = self::getContainer()->get('doctrine.orm.entity_manager');
        self::assertInstanceOf(EntityManagerInterface::class, $entities);
        EmptyDatabase::rowsIn(self::getContainer());
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $this->command = new CommandTester(new Application($kernel)->find('intakt:budget:replay'));
    }

    private function executeScript(string $contents): void
    {
        $script = sys_get_temp_dir().'/intakt-day-'.bin2hex(random_bytes(4)).'.txt';
        file_put_contents($script, $contents);

        try {
            $this->command->execute(['script' => $script]);
        } finally {
            unlink($script);
        }
    }

    /**
     * @return list<string>
     */
    private function linesOf(string $display): array
    {
        return array_values(array_filter(array_map(trim(...), explode("\n", $display)), static fn (string $line): bool => '' !== $line));
    }
}
