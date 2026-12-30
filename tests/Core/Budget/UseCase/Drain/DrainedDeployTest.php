<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Budget\Contract\DeployReviewAdmission;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployMark;
use Intakt\Core\Budget\Infrastructure\DeployMarkUnusable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployReport;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use Intakt\Core\Budget\UseCase\Drain\DeployStop;
use Intakt\Core\Budget\UseCase\Drain\DrainedDeploy;
use Intakt\Core\Budget\UseCase\Drain\IdleWaitEnd;
use Intakt\Core\Build\Contract\RunningBuildClaims;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\RestartableDatabaseServer;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\Key;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\PersistingStoreInterface;
use Symfony\Component\Lock\Store\InMemoryStore;

// The clocks are mocked and every step is forced from inside the wait or the command, so the order never depends on time; the commands are real processes.
#[Group('persistence')]
#[CoversClass(DrainedDeploy::class)]
#[CoversClass(DeployReport::class)]
#[CoversClass(DeployStop::class)]
#[UsesClass(DeployIdle::class)]
#[UsesClass(DeployProcesses::class)]
#[UsesClass(DeployGroupCleanup::class)]
#[UsesClass(DeployRun::class)]
#[UsesClass(DeployEnd::class)]
#[UsesClass(IdleWaitEnd::class)]
#[UsesClass(DeployInProgress::class)]
#[UsesClass(DeployMark::class)]
#[UsesClass(DeployMarkUnusable::class)]
#[UsesClass(DeployOwnership::class)]
#[UsesClass(OwnerHoldEnd::class)]
#[UsesClass(DeployReviewAdmissionMark::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
#[UsesClass(SlotClaim::class)]
final class DrainedDeployTest extends KernelTestCase
{
    private const int DAY = 86400;

    private MockClock $wall;

    private MockClock $waiting;

    private OwnerHolds $holds;

    private LockFactory $locks;

    private DeployReviewAdmissionMark $admission;

    private Connection $deploysConnection;

    private DeployReviewAdmissionMark $deploysAdmission;

    private string $directory;

    private BufferedOutput $output;

    private string $printed = '';

    public function testTheCommandRunsOnADrainedInstallWithReviewsHeldBackAndTheDrainIsLiftedAfterIt(): void
    {
        $exit = $this->deploy(['sh', '-c', 'cat "$1"; echo "problem" >&2', 'sh', $this->markFile()]);

        self::assertSame(Command::SUCCESS, $exit, $this->printed());
        self::assertMatchesRegularExpression('/\{"drain":"[0-9a-f]{32}","closed":true\}/', $this->printed());
        self::assertStringContainsString('problem', $this->printed());
        self::assertStringContainsString('the deploy\'s drain is lifted', $this->printed());
        $this->assertNothingIsHeldBack();
    }

    public function testTheCommandStartsOnlyOnceTheRunningBuildHasStopped(): void
    {
        $sleeps = 0;
        $exit = $this->deploy(
            ['cat', $this->directory.'/build-stopped'],
            $this->idle(function () use (&$sleeps): bool {
                if (++$sleeps < 3) {
                    return true;
                }

                new Filesystem()->dumpFile($this->directory.'/build-stopped', 'the build had stopped');

                return false;
            }),
        );

        self::assertSame(Command::SUCCESS, $exit, $this->printed());
        self::assertStringContainsString('the build had stopped', $this->printed());
        self::assertEquals(new DateTimeImmutable('2026-12-15T10:00:02Z'), $this->waiting->now());
    }

    public function testTheDrainHoldsHoweverLongTheCommandRunsAndIsLiftedAfterIt(): void
    {
        $heldWhileItRan = null;

        $exit = $this->deployACommandDuringWhich(function () use (&$heldWhileItRan): void {
            $this->wall->sleep(400 * self::DAY);
            $heldWhileItRan = $this->holds->inEffect(SharedHold::Drain);
        });

        self::assertTrue($heldWhileItRan);
        self::assertSame(Command::SUCCESS, $exit, $this->printed());
        $this->assertNothingIsHeldBack();
    }

    public function testACommandThatRestartsTheDatabaseServerStillEndsAsDeployedWithTheDrainLifted(): void
    {
        $server = $this->deployOnARestartableServer();

        $exit = $this->deployACommandDuringWhich($server->restart(...));

        self::assertSame(Command::SUCCESS, $exit, $this->printed());
        self::assertStringContainsString('the deploy\'s drain is lifted', $this->printed());
        $this->assertNothingIsHeldBack();
    }

    public function testALiftThatStillFailsAfterTheCommandKeepsTheDrainAndReviewsHeldBackAndSaysHowToLiftIt(): void
    {
        $server = $this->deployOnARestartableServer();

        try {
            $this->deployACommandDuringWhich($server->stop(...));
            self::fail('A deploy whose drain could not be lifted was reported as done.');
        } catch (RuntimeException $failed) {
            self::assertStringContainsString(RestartableDatabaseServer::GONE, $failed->getMessage());
        }

        self::assertStringContainsString('The deploy\'s command succeeded', $this->printed());
        self::assertStringContainsString('lift it with intakt:undrain', $this->printed());
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        self::assertTrue($this->admission->closedByADeploy());
        self::assertFalse($this->ownership()->isTaken());
    }

    /**
     * @param non-empty-list<string> $command
     */
    #[TestWith([['sh', '-c', 'exit 3']], 'a command that exits with another code than 0')]
    #[TestWith([['intakt-no-such-command']], 'a command that cannot be started')]
    #[TestWith([['sh', '-c', 'kill -9 $$']], 'a command ended by a signal')]
    public function testACommandThatFailsEndsTheDeployAsFailedAndLiftsItsDrain(array $command): void
    {
        $exit = $this->deploy($command);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('The deploy\'s command failed', $this->printed());
        self::assertStringContainsString('the deploy\'s drain is lifted', $this->printed());
        $this->assertNothingIsHeldBack();
    }

    public function testABuildThatRunsThroughTheWholeWaitKeepsTheCommandFromStartingAndTheDrainIsLifted(): void
    {
        $exit = $this->deploy(['touch', $this->started()], $this->idle(function (): bool {
            $this->waiting->sleep(3600);

            return true;
        }));

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('A build still ran after 4 hours', $this->printed());
        self::assertFileDoesNotExist($this->started());
        self::assertGreaterThanOrEqual(new DateTimeImmutable('2026-12-15T14:00:00Z'), $this->waiting->now());
        $this->assertNothingIsHeldBack();
    }

    #[TestWith([SIGINT], 'Ctrl-C')]
    #[TestWith([SIGTERM], 'a service manager\'s stop')]
    #[TestWith([SIGHUP], 'a closed terminal')]
    public function testAStopDuringTheWaitLiftsTheDrainStartsNoCommandAndGivesTheSignalBack(int $signal): void
    {
        $before = pcntl_signal_get_handler($signal);
        $dispatchedAtOnce = pcntl_async_signals(false);

        $exit = $this->deploy(['touch', $this->started()], $this->idle(static function () use ($signal): bool {
            posix_kill((int) getmypid(), $signal);

            return true;
        }));
        $dispatchedAtOnceAfterIt = pcntl_async_signals($dispatchedAtOnce);

        self::assertFalse($dispatchedAtOnceAfterIt);
        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('stopped while it waited', $this->printed());
        self::assertFileDoesNotExist($this->started());
        self::assertSame($before, pcntl_signal_get_handler($signal));
        $this->assertNothingIsHeldBack();
    }

    // The lock store sends the stop, because the final idle check gives the round-start lock back after the wait's own last look at the stop.
    public function testAStopThatComesRightAfterTheInstallWasFoundIdleStillStartsNoCommand(): void
    {
        $store = new readonly class implements PersistingStoreInterface {
            private InMemoryStore $locks;

            public function __construct()
            {
                $this->locks = new InMemoryStore();
            }

            public function save(Key $key): void
            {
                $this->locks->save($key);
            }

            public function delete(Key $key): void
            {
                $this->locks->delete($key);
                posix_kill((int) getmypid(), SIGTERM);
            }

            public function exists(Key $key): bool
            {
                return $this->locks->exists($key);
            }

            public function putOffExpiration(Key $key, float $ttl): void
            {
                $this->locks->putOffExpiration($key, $ttl);
            }
        };

        $exit = $this->deploy(['touch', $this->started()], $this->idle(static fn (): bool => false, new LockFactory($store)));

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('stopped while it waited', $this->printed());
        self::assertFileDoesNotExist($this->started());
        $this->assertNothingIsHeldBack();
    }

    // A process table that cannot be listed shows nothing gone, and the cleanup's clock moves only when it sleeps, so its deadline passes at once.
    public function testACleanupThatCannotBeConfirmedLeavesTheDrainAndKeepsReviewsHeldBack(): void
    {
        $exit = $this->deploy(['echo', 'deployed'], null, new DeployGroupCleanup(new MockClock(), $this->directory.'/no-process-table'));

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('may still run', $this->printed());
        self::assertStringContainsString('intakt:undrain', $this->printed());
        $this->wall->sleep(400 * self::DAY);
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        self::assertTrue($this->admission->closedByADeploy());
    }

    public function testADeployAfterOneWhoseCommandMayStillRunIsRefusedAndLeavesThatDrain(): void
    {
        $this->deploy(['true'], null, new DeployGroupCleanup(new MockClock(), $this->directory.'/no-process-table'));
        $left = (string) file_get_contents($this->markFile());
        $this->printed();
        $this->printed = '';

        try {
            $this->deploy(['touch', $this->started()]);
            self::fail('A deploy took over the drain of one whose command may still run.');
        } catch (DeployInProgress $refused) {
            self::assertStringContainsString('its command may still run', $refused->getMessage());
        }

        self::assertSame('', $this->printed());
        self::assertFileDoesNotExist($this->started());
        self::assertStringEqualsFile($this->markFile(), $left);
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        self::assertFalse($this->ownership()->isTaken());
    }

    public function testAnIdleReadThatFailsLeavesTheDrainAndSaysHowToLiftIt(): void
    {
        $failure = new RuntimeException('lock store unreadable');

        try {
            $this->deploy(['touch', $this->started()], $this->idle(static fn (): bool => throw $failure));
            self::fail('A failed idle read was reported as a deploy.');
        } catch (RuntimeException $failed) {
            self::assertSame($failure, $failed);
        }

        self::assertStringContainsString('lift it with intakt:undrain', $this->printed());
        self::assertFileDoesNotExist($this->started());
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
        self::assertFalse($this->ownership()->isTaken());
    }

    // A folder at the mark's path, because it fails the placement for every user, root too.
    public function testAPlacementThatFailsSaysThatADrainMayStayAndStartsNoCommand(): void
    {
        new Filesystem()->mkdir($this->markFile());

        try {
            $this->deploy(['touch', $this->started()]);
            self::fail('A deploy without its drain was reported as done.');
        } catch (DeployMarkUnusable) {
            self::assertStringContainsString('lift it with intakt:undrain', $this->printed());
        }

        self::assertFileDoesNotExist($this->started());
        self::assertFalse($this->ownership()->isTaken());
    }

    public function testADrainThatIsNoLongerTheDeploysStaysInPlaceAndEndsTheDeployAsFailed(): void
    {
        $exit = $this->deploy(['sh', '-c', 'printf \'{"drain":null,"closed":true}\' > "$1"', 'sh', $this->markFile()]);

        self::assertSame(Command::FAILURE, $exit);
        self::assertStringContainsString('no longer in effect', $this->printed());
        self::assertTrue($this->holds->inEffect(SharedHold::Drain));
    }

    public function testADrainTheOwnerPlacedBeforeTheDeployEndsWithTheDeploys(): void
    {
        $this->admission->placeAnOwnersDrain($this->wall->now()->modify('+3 days'));

        self::assertSame(Command::SUCCESS, $this->deploy(['true']), $this->printed());

        $this->assertNothingIsHeldBack();
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $this->directory = sys_get_temp_dir().'/intakt-drained-deploy-'.bin2hex(random_bytes(6));
        // Empty, so the cleanup judges the deploy's group by its signals alone and the machine's other processes cannot decide the end.
        new Filesystem()->mkdir($this->directory.'/proc');
        $this->wall = new MockClock('2026-12-15T10:00:00Z');
        $this->waiting = new MockClock('2026-12-15T10:00:00Z');
        $this->holds = new OwnerHolds($connection, $this->wall);
        $this->locks = new LockFactory(new InMemoryStore());
        $this->admission = $this->admissionOver($this->holds);
        $this->deploysConnection = $connection;
        $this->deploysAdmission = $this->admission;
        $this->output = new BufferedOutput();
    }

    protected function tearDown(): void
    {
        $this->deploysConnection->close();
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    private function markFile(): string
    {
        return $this->directory.'/review-admission-closed';
    }

    // The command goes on only once its first output ran the step, so the step surely comes while it runs; it gives up after about a minute, so output that never arrives fails the test instead of hanging it.
    /**
     * @param Closure(): void $step
     */
    private function deployACommandDuringWhich(Closure $step): int
    {
        $this->output = new class(function () use ($step): void {
            $step();
            new Filesystem()->touch($this->directory.'/step-taken');
        }) extends BufferedOutput {
            /**
             * @param Closure(): void $commandRuns
             */
            public function __construct(private readonly Closure $commandRuns)
            {
                parent::__construct();
            }

            protected function doWrite(string $message, bool $newline): void
            {
                parent::doWrite($message, $newline);

                if (str_contains($message, 'the command runs')) {
                    ($this->commandRuns)();
                }
            }
        };

        return $this->deploy(['sh', '-c', 'echo "the command runs"; tries=0; until [ -e "$1" ]; do tries=$((tries + 1)); [ "$tries" -lt 6000 ] || exit 1; sleep 0.01; done', 'sh', $this->directory.'/step-taken']);
    }

    // Only the deploy goes through this server, so the test still reads the drain when the deploy no longer can.
    private function deployOnARestartableServer(): RestartableDatabaseServer
    {
        $server = new RestartableDatabaseServer();
        $this->deploysConnection = DriverManager::getConnection($this->deploysConnection->getParams(), new Configuration()->setMiddlewares([$server]));
        $this->deploysAdmission = $this->admissionOver(new OwnerHolds($this->deploysConnection, $this->wall));

        return $server;
    }

    private function admissionOver(OwnerHolds $holds): DeployReviewAdmissionMark
    {
        return new DeployReviewAdmissionMark($this->directory, $holds, $this->ownership(), $this->locks);
    }

    /**
     * @param non-empty-list<string> $command
     */
    private function deploy(array $command, ?DeployIdle $idle = null, ?DeployGroupCleanup $cleanup = null): int
    {
        $deploy = new DrainedDeploy(
            $this->ownership(),
            $this->deploysAdmission,
            $idle ?? $this->idle(static fn (): bool => false),
            new DeployProcesses($cleanup ?? new DeployGroupCleanup(processTable: $this->directory.'/proc')),
            $this->deploysConnection,
        );

        return $deploy->run($command, new SymfonyStyle(new ArrayInput([]), $this->output));
    }

    private function ownership(): DeployOwnership
    {
        return new DeployOwnership($this->directory, new MockClock());
    }

    /**
     * @param Closure(): bool $buildRuns
     */
    private function idle(Closure $buildRuns, ?LockFactory $locks = null): DeployIdle
    {
        $claims = self::createStub(CurrentBuildClaims::class);
        $claims->method('held')->willReturn([new SlotClaim('demo', 7, 1, new DateTimeImmutable('2026-12-15T09:00:00Z'))]);
        $running = self::createStub(RunningBuildClaims::class);
        $running->method('isRunning')->willReturnCallback($buildRuns);

        return new DeployIdle($claims, $running, $locks ?? $this->locks, $this->deploysAdmission, $this->waiting);
    }

    private function started(): string
    {
        return $this->directory.'/started';
    }

    // Joined, because SymfonyStyle wraps its blocks at the terminal width and a phrase may span two lines.
    private function printed(): string
    {
        $this->printed .= $this->output->fetch();

        return (string) preg_replace('/\s+/', ' ', $this->printed);
    }

    private function assertNothingIsHeldBack(): void
    {
        self::assertFalse($this->holds->inEffect(SharedHold::Drain));
        self::assertFileDoesNotExist($this->markFile());
        self::assertTrue($this->locks->createLock(DeployReviewAdmission::ROUND_START_LOCK)->acquire(false));
    }
}
