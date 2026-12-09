<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\TableNotFoundException;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployDrain;
use Intakt\Core\Budget\UseCase\Drain\OneDeployAtATime;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use Intakt\Tests\Application\EmptyDatabase;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\FlockStore;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;

// The owner runs in a process with a kernel of its own and signals once its drain is committed, so every case acts in a forced order against a live, an ended or a killed owner on the same lock directory and database.
#[CoversClass(DeployDrain::class)]
#[CoversClass(DeployOwnership::class)]
#[CoversClass(OneDeployAtATime::class)]
#[CoversClass(UndrainCommand::class)]
#[UsesClass(OwnerHolds::class)]
#[UsesClass(SharedHold::class)]
final class DeployDrainTest extends KernelTestCase
{
    private const string OWNER_UNTIL = '2999-01-01 00:00:00';

    private const string FIXTURE = __DIR__.'/../../Fixtures/deploy-owner.php';

    private ?Process $owner = null;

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
    }

    public function testASecondDeployInAProcessOfItsOwnIsRefusedOnTheSameLockDirectory(): void
    {
        $this->ownerStarted();

        $second = new Process([PHP_BINARY, self::FIXTURE, 'own', '2999-06-01T00:00Z']);
        $second->run();

        self::assertSame(1, $second->getExitCode());
        self::assertStringStartsWith('refused:', $second->getOutput());
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
        $lockFiles = glob($this->lockDirectory().'/sf.intakt-deploy.*.lock');
        self::assertIsArray($lockFiles);
        self::assertCount(1, $lockFiles);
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

    public function testUndrainLeavesTheDrainInPlaceWhenTheDeployLockCannotBeRead(): void
    {
        $this->holds()->place(SharedHold::Drain, new DateTimeImmutable('2999-01-01T00:00Z'));
        $directory = $this->scratchDirectory();
        $locks = new LockFactory(new FlockStore($directory));
        // A file where the directory was, so opening the lock file fails for any user, root included.
        rmdir($directory);
        touch($directory);
        $output = new BufferedOutput();

        $status = new UndrainCommand($this->holds(), new DeployOwnership($locks))(new SymfonyStyle(new ArrayInput([]), $output));

        self::assertSame(Command::FAILURE, $status);
        self::assertStringContainsString('The deploy lock could not be read', $output->fetch());
        self::assertSame(self::OWNER_UNTIL, $this->drainUntil());
    }

    public function testADeployWhoseDrainCannotBePlacedGivesItsOwnershipBack(): void
    {
        $ownership = new DeployOwnership(new LockFactory(new FlockStore($this->scratchDirectory())));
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
    }

    protected function tearDown(): void
    {
        $this->owner?->stop(0);
        new Filesystem()->remove($this->scratch);
        parent::tearDown();
    }

    // Waits for the owner's line, because it prints it only after its drain committed under the lock, which forces every order below.
    private function ownerStarted(): Process
    {
        $owner = new Process([PHP_BINARY, self::FIXTURE, 'own', '2999-01-01T00:00Z']);
        $this->ownerInput = new InputStream();
        $owner->setInput($this->ownerInput);
        $owner->start();
        $this->owner = $owner;
        $owner->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        self::assertSame('owner'.PHP_EOL, $owner->getOutput(), $owner->getErrorOutput());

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

    private function console(string $command): CommandTester
    {
        $kernel = self::$kernel;
        self::assertNotNull($kernel);
        $tester = new CommandTester(new Application($kernel)->find($command));
        $tester->execute([]);

        return $tester;
    }

    private function lockDirectory(): string
    {
        return self::getContainer()->getParameter(BudgetServices::DEPLOY_LOCK_DIRECTORY);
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

    private function connection(): Connection
    {
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);

        return $connection;
    }
}
