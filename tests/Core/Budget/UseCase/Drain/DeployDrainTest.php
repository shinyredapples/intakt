<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployLock;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployDrain;
use Intakt\Core\Budget\UseCase\Drain\OneDeployAtATime;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use Intakt\Tests\Support\PinnableClock;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// The owner runs in a process with a kernel of its own and signals once its drain is committed, so every case acts in a forced order against a live, an ended or a killed owner on the same lock directory and database.
#[CoversClass(DeployDrain::class)]
#[CoversClass(DeployOwnership::class)]
#[CoversClass(DeployLock::class)]
#[CoversClass(DeployLockUnreadable::class)]
#[CoversClass(OneDeployAtATime::class)]
#[CoversClass(UndrainCommand::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
final class DeployDrainTest extends KernelTestCase
{
    private const string OWNER_UNTIL = '2999-01-01 00:00:00';

    private const string FIXTURE = __DIR__.'/../../Fixtures/deploy-owner.php';

    private const string START = '2026-12-09 12:00:00';

    private ?Process $owner = null;

    private ?int $ownerChild = null;

    private InputStream $ownerInput;

    /** @var list<string> */
    private array $scratch = [];

    public function testASecondDeployIsRefusedWithoutChangingTheFirstDeploysDrain(): void
    {
        $this->ownerStarted();

        try {
            $this->deployDrain()->place(new DateTimeImmutable('2999-06-01T00:00Z'))->release();
            self::fail('The second deploy took the install.');
        } catch (OneDeployAtATime $refused) {
            self::assertStringContainsString('Another deploy owns this install', $refused->getMessage());
        }

        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
        self::assertGreaterThanOrEqual('2026-12-09 12:00:02', $this->clock()->now()->format('Y-m-d H:i:s'));
    }

    public function testASecondDeployInAProcessOfItsOwnIsRefusedOnTheSameLockDirectory(): void
    {
        $this->ownerStarted();

        $second = new Process([PHP_BINARY, self::FIXTURE, 'own', '2999-06-01T00:00Z']);
        $second->run();

        self::assertSame(1, $second->getExitCode());
        self::assertStringStartsWith('refused:', $second->getOutput());
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
        self::assertSame(['intakt-deploy.lock'], array_values(array_diff((array) scandir($this->lockDirectory()), ['.', '..'])));
    }

    public function testUndrainLeavesTheDrainOfALiveDeployInPlace(): void
    {
        $this->ownerStarted();

        $undrain = $this->console('intakt:undrain');

        self::assertSame(Command::FAILURE, $undrain->getStatusCode());
        self::assertStringContainsString('A running deploy owns the drain', $undrain->getDisplay());
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeploy(): void
    {
        $owner = $this->ownerStarted();

        $owner->signal(SIGKILL);
        $owner->wait();
        $undrain = $this->console('intakt:undrain');

        self::assertSame(SIGKILL, $owner->getTermSignal());
        self::assertSame(Command::SUCCESS, $undrain->getStatusCode());
        self::assertStringContainsString('the owner\'s drain is lifted', $undrain->getDisplay());
        self::assertNull($this->drainUntil());
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeployWhoseChildProcessStillRuns(): void
    {
        $owner = $this->ownerStarted('child');

        $owner->signal(SIGKILL);
        $owner->wait();
        $undrain = $this->console('intakt:undrain');

        self::assertNotNull($this->ownerChild);
        self::assertTrue(posix_kill($this->ownerChild, 0), 'The deploy\'s child ended with it.');
        self::assertSame(Command::SUCCESS, $undrain->getStatusCode(), $undrain->getDisplay());
        self::assertNull($this->drainUntil());
    }

    public function testADeployThatEndedLetsTheNextDeployOwnTheInstall(): void
    {
        $owner = $this->ownerStarted();

        $this->ownerInput->close();
        $owner->wait();
        $next = $this->deployDrain()->place(new DateTimeImmutable('2999-06-01T00:00Z'));
        $next->release();

        self::assertSame(0, $owner->getExitCode());
        self::assertSame('2999-06-01 00:00:00', $this->drainUntil());
    }

    public function testADeployThatStartsWhileAnUndrainLiftsWaitsAndPlacesItsDrainAfterTheLift(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));
        $directory = $this->scratchDirectory();
        $clock = new PinnableClock(new MockClock(self::START));
        $undrainHolding = $this->ownership($directory)->claim();
        self::assertNotNull($undrainHolding);
        // The undrain finishes its lift during the deploy's first wait, because a lift of milliseconds ends while a deploy started meanwhile waits.
        $clock->workOnEachSleep(function () use (&$undrainHolding): void {
            if ($undrainHolding instanceof DeployLock) {
                self::assertTrue($this->holds()->lift(SharedHold::Drain));
                $undrainHolding->release();
                $undrainHolding = null;
            }
        });

        $placed = new DeployDrain(new DeployOwnership($directory, $clock), $this->holds())->place(new DateTimeImmutable('2999-06-01T00:00Z'));
        $placed->release();

        self::assertNull($undrainHolding);
        self::assertSame('2999-06-01 00:00:00', $this->drainUntil());
    }

    public function testAnUndrainKeepsTheDeployLockUntilItsDeleteOfTheDrainFinishes(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));
        $directory = $this->scratchDirectory();
        $refusedDuringTheDelete = false;
        $duringTheDelete = function () use ($directory, &$refusedDuringTheDelete): void {
            try {
                new DeployDrain($this->ownership($directory), $this->holds())->place(new DateTimeImmutable('2999-06-01T00:00Z'))->release();
            } catch (OneDeployAtATime) {
                $refusedDuringTheDelete = true;
            }
        };
        $connection = DriverManager::getConnection($this->connection()->getParams(), new Configuration()->setMiddlewares([new ADeployStartsDuringTheLift($duringTheDelete)]));
        $output = new BufferedOutput();

        $status = new UndrainCommand(new OwnerHolds($connection, new MockClock()), $this->ownership($directory))(new SymfonyStyle(new ArrayInput([]), $output));
        new DeployDrain($this->ownership($directory), $this->holds())->place(new DateTimeImmutable('2999-06-01T00:00Z'))->release();

        self::assertSame(Command::SUCCESS, $status, $output->fetch());
        self::assertTrue($refusedDuringTheDelete, 'A deploy took the lock while the undrain was still deleting the drain.');
        self::assertSame('2999-06-01 00:00:00', $this->drainUntil());
    }

    public function testADeployIsRefusedWhenTheLockStaysHeldThroughItsWait(): void
    {
        $directory = $this->scratchDirectory();
        $clock = new MockClock(self::START);
        $held = $this->ownership($directory)->claim();
        self::assertNotNull($held);

        try {
            $this->expectException(OneDeployAtATime::class);
            new DeployDrain(new DeployOwnership($directory, $clock), $this->holds())->place(new DateTimeImmutable('2999-06-01T00:00Z'))->release();
        } finally {
            $held->release();
            self::assertSame('2026-12-09 12:00:02', $clock->now()->format('Y-m-d H:i:s'));
            self::assertNull($this->drainUntil());
        }
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryIsAFileFromTheStart(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));
        $directory = $this->scratchDirectory();
        // A file where the directory should be before anything is built, so opening the lock file fails for any user, root included.
        rmdir($directory);
        touch($directory);

        [$status, $display] = $this->undrainOn($directory);

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('The deploy lock could not be read, so the drain stays in effect', $display);
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));
        $file = $this->scratchDirectory().'/a-file';
        touch($file);

        [$status, $display] = $this->undrainOn($file.'/locks');

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('The deploy lock could not be read', $display);
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
    }

    public function testUndrainLiftsTheDrainWhenTheLockDirectoryIsMissing(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));

        [$status] = $this->undrainOn($this->scratchDirectory().'/not/yet');

        self::assertSame(Command::SUCCESS, $status);
        self::assertNull($this->drainUntil());
    }

    public function testADeployWhoseLockCannotBeReadPlacesNoDrain(): void
    {
        $file = $this->scratchDirectory().'/a-file';
        touch($file);

        try {
            $this->expectException(DeployLockUnreadable::class);
            new DeployDrain($this->ownership($file), $this->holds())->place(new DateTimeImmutable('2999-06-01T00:00Z'))->release();
        } finally {
            self::assertNull($this->drainUntil());
        }
    }

    public function testADeployWhoseDrainCannotBePlacedGivesItsOwnershipBack(): void
    {
        $ownership = $this->ownership($this->scratchDirectory());
        $tableless = new OwnerHolds(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]), new MockClock());

        try {
            $placed = new DeployDrain($ownership, $tableless)->place(new DateTimeImmutable('2999-01-01T00:00Z'));
            $placed->release();
            self::fail('The drain was placed without its table.');
        } catch (TableNotFoundException) {
        }

        $next = $ownership->claim();
        self::assertNotNull($next);
        $next->release();
    }

    protected function setUp(): void
    {
        EmptyDatabase::rowsIn(self::getContainer());
        $this->clock()->pinAt(self::START);
    }

    protected function tearDown(): void
    {
        $this->owner?->stop(0);

        if (null !== $this->ownerChild) {
            posix_kill($this->ownerChild, SIGKILL);
        }

        new Filesystem()->remove($this->scratch);
        parent::tearDown();
    }

    // Waits for the owner's line, because it prints it only after its drain committed under the lock, which forces every order below.
    private function ownerStarted(string ...$arguments): Process
    {
        $owner = new Process([PHP_BINARY, self::FIXTURE, 'own', '2999-01-01T00:00Z', ...$arguments]);
        $this->ownerInput = new InputStream();
        $owner->setInput($this->ownerInput);
        $owner->start();
        $this->owner = $owner;
        $owner->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        self::assertMatchesRegularExpression('/^owner( child (\d+))?\n$/', $owner->getOutput(), $owner->getErrorOutput());

        if (1 === preg_match('/^owner child (\d+)$/', trim($owner->getOutput()), $child)) {
            $this->ownerChild = (int) $child[1];
        }

        return $owner;
    }

    private function deployDrain(): DeployDrain
    {
        $drain = self::getContainer()->get(DeployDrain::class);
        self::assertInstanceOf(DeployDrain::class, $drain);

        return $drain;
    }

    private function drainUntil(): ?string
    {
        $until = $this->connection()->fetchOne('SELECT until FROM budget_owner_hold WHERE hold = ?', [SharedHold::Drain->value]);

        if (false === $until) {
            return null;
        }

        self::assertIsString($until);

        return $until;
    }

    private function clock(): PinnableClock
    {
        $clock = self::getContainer()->get(ClockInterface::class);
        self::assertInstanceOf(PinnableClock::class, $clock);

        return $clock;
    }

    private function lockDirectory(): string
    {
        return self::getContainer()->getParameter(BudgetServices::DEPLOY_LOCK_DIRECTORY);
    }

    private function console(string $command): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find($command));
        $tester->execute([]);

        return $tester;
    }

    private function holds(): OwnerHolds
    {
        return new OwnerHolds($this->connection(), new MockClock());
    }

    private function scratchDirectory(): string
    {
        $directory = sys_get_temp_dir().'/deploy-locks-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($directory);
        $this->scratch[] = $directory;

        return $directory;
    }

    private function ownership(string $directory): DeployOwnership
    {
        return new DeployOwnership($directory, new MockClock(self::START));
    }

    /**
     * @return array{int, string}
     */
    private function undrainOn(string $directory): array
    {
        $output = new BufferedOutput();
        $status = new UndrainCommand($this->holds(), $this->ownership($directory))(new SymfonyStyle(new ArrayInput([]), $output));

        return [$status, $output->fetch()];
    }

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
