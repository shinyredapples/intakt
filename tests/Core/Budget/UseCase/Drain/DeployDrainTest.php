<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// Each process is its own install process on one SQLite file and one share directory, because the deploy lock only means something between processes; the test waits for each process's report before the next step, so the order is forced, never raced.
#[CoversClass(DeployOwnership::class)]
#[CoversClass(DeployInProgress::class)]
#[CoversClass(DeployLockUnreadable::class)]
#[CoversClass(UndrainCommand::class)]
#[CoversClass(DrainCommand::class)]
#[CoversClass(DeployIdle::class)]
#[CoversClass(DeployReviewAdmissionMark::class)]
#[CoversClass(ReviewSlots::class)]
final class DeployDrainTest extends TestCase
{
    private const int SECONDS_TO_WAIT = 60;

    private const int SIGKILL = 9;

    private const string CLAIMED = '/^claimed\n/m';

    private const string WAITING = '/^waiting\n/m';

    private const string IDLE = '/^idle\n/m';

    private string $directory;

    private string $share;

    private ?Process $owner = null;

    /** @var list<Process> */
    private array $processes = [];

    private ?int $child = null;

    public function testUndrainLeavesTheDrainOfALiveDeployInPlace(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('The deploy lock is busy', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertFileExists($this->share.'/test/deploy/intakt-deploy.lock');
    }

    public function testUndrainLeavesTheDrainADeployPlacedWhileThatDeployRuns(): void
    {
        $this->migrateTheInstall();
        $this->startADeploy('+1 hour');
        $placed = $this->drainEnd();

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('The deploy lock is busy', $this->oneLine($undrain->getOutput()));
        self::assertSame($placed, $this->drainEnd());
    }

    public function testADrainIsRefusedWhileADeployHoldsTheLockAndItsDrainStays(): void
    {
        $this->migrateTheInstall();
        $this->startADeploy('+1 hour');
        $placed = $this->drainEnd();

        $drain = $this->console(['intakt:drain', '+3 hours']);

        self::assertSame(1, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('The deploy lock is busy', $this->oneLine($drain->getOutput()));
        self::assertSame($placed, $this->drainEnd());
    }

    public function testADrainSetsItsEndOnceTheDeployHasGivenTheLockBack(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $deploy = $this->start(['--deploy=+1 hour', '--until-told'], self::CLAIMED, $word);
        $placed = $this->drainEnd();
        $refused = $this->console(['intakt:drain', '+3 hours']);
        self::assertSame(1, $refused->getExitCode(), $refused->getOutput());

        $word->write("done\n");
        $word->close();
        $deploy->wait();
        $drain = $this->console(['intakt:drain', '+3 hours']);

        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('Draining until', $drain->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertGreaterThan($placed, $this->drainEnd());
    }

    public function testADrainChangesNothingWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->share = $this->directory.'/a-file/share';
        new Filesystem()->dumpFile($this->directory.'/a-file', 'not a directory');
        $this->migrateTheInstall();

        $drain = $this->console(['intakt:drain', '+3 hours']);

        self::assertSame(1, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($drain->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeploy(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);
        $refused = $this->console(['intakt:undrain']);
        self::assertSame(1, $refused->getExitCode(), $refused->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());

        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('the owner\'s drain is lifted', $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testTheOwnerUndrainsTheDrainOfAKilledDeployWhoseChildProcessStillRuns(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner(['--with-child']);

        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);

        self::assertNotNull($this->child);
        self::assertTrue(posix_kill($this->child, 0), 'The deploy\'s child process should still run.');
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testANewDeployClaimsOwnershipAfterTheKilledOwnersDrainIsLifted(): void
    {
        $this->migrateTheInstall();
        $this->owner = $this->startADeploy('+1 hour');
        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());

        $next = $this->startADeploy('+3 hours');

        self::assertDoesNotMatchRegularExpression(self::WAITING, $next->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testASecondDeploySharingTheInstallDirectoryIsRefusedBeforeItCanPlaceADrain(): void
    {
        $this->migrateTheInstall();
        $this->startADeploy('+1 hour');
        $placed = $this->drainEnd();

        $second = $this->runADeploy('+3 hours');

        self::assertSame(1, $second->getExitCode(), $second->getOutput());
        self::assertMatchesRegularExpression('/^refused: Another deploy is running/', $second->getOutput());
        self::assertSame($placed, $this->drainEnd());
    }

    public function testADeployIsRefusedWhenTheLockStaysHeldThroughItsWait(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);
        $placed = $this->drainEnd();

        $deploy = $this->runADeploy('+3 hours');

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertMatchesRegularExpression('/^refused: Another deploy is running: .* for the whole wait/', $deploy->getOutput());
        self::assertNotNull($this->owner);
        self::assertTrue($this->owner->isRunning(), 'The owner should still hold the lock.');
        self::assertSame($placed, $this->drainEnd());
    }

    public function testADeployThatStartsWhileAnUndrainLiftsWaitsAndPlacesItsDrainAfterTheLift(): void
    {
        $this->drainTheInstall();
        $owners = $this->drainEnd();
        $word = new InputStream();
        $lift = $this->start(['--lift'], '/^lifting\n/m', $word);

        $deployWord = new InputStream();
        $deploy = $this->start(['--deploy=+3 hours', '--hold-clock'], self::WAITING, $deployWord);
        self::assertDoesNotMatchRegularExpression(self::CLAIMED, $deploy->getOutput());
        $word->write("go\n");
        $word->close();
        $lift->wait();
        $deployWord->write("lock given back\n");
        $deployWord->close();
        $deploy->waitUntil(static fn (): bool => 1 === preg_match(self::CLAIMED, $deploy->getOutput()));

        self::assertSame("lifting\nlifted\n", $lift->getOutput(), $lift->getErrorOutput());
        self::assertSame("waiting\nclaimed\n", $deploy->getOutput(), $deploy->getErrorOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertGreaterThan($owners, $this->drainEnd());
    }

    public function testADeployClaimsOwnershipOnceTheEarlierDeployHasEnded(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $earlier = $this->start(['--deploy=+1 hour', '--until-told'], self::CLAIMED, $word);
        $placed = $this->drainEnd();

        $nextWord = new InputStream();
        $next = $this->start(['--deploy=+3 hours', '--hold-clock'], self::WAITING, $nextWord);
        $word->write("done\n");
        $word->close();
        $earlier->wait();
        $nextWord->write("lock given back\n");
        $nextWord->close();
        $next->waitUntil(static fn (): bool => 1 === preg_match(self::CLAIMED, $next->getOutput()));

        self::assertSame(0, $earlier->getExitCode(), $earlier->getErrorOutput());
        self::assertSame("waiting\nclaimed\n", $next->getOutput(), $next->getErrorOutput());
        self::assertGreaterThan($placed, $this->drainEnd());
    }

    public function testADeployFindsTheInstallIdleWhenAHeldSlotsBuildIsNotRunning(): void
    {
        $this->migrateTheInstall();
        $parked = $this->runTheFixture(['--hold-a-build=parked']);
        self::assertSame("held slot 2 for task 7\n", $parked->getOutput(), $parked->getErrorOutput());

        $deploy = $this->start(['--deploy=+1 hour', '--wait-idle'], self::IDLE);

        self::assertSame("claimed\nidle\n", $deploy->getOutput(), $deploy->getErrorOutput());
        self::assertSame(1, $this->heldSlots());
    }

    // The deploy reports its first sleep only after it found the build running, and the build stops only on the test's word after that report, so the order is forced.
    public function testARunningBuildKeepsADeployWaitingUntilItStopsWhileItsSlotStaysHeld(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $build = $this->start(['--hold-a-build=running'], '/^running\n/m', $word);

        $deploy = $this->start(['--deploy=+1 hour', '--wait-idle'], self::WAITING);
        self::assertDoesNotMatchRegularExpression(self::IDLE, $deploy->getOutput());
        $word->write("stop\n");
        $word->close();
        $build->wait();
        $deploy->waitUntil(static fn (): bool => 1 === preg_match(self::IDLE, $deploy->getOutput()));

        self::assertSame("held slot 2 for task 7\nrunning\nstopped\n", $build->getOutput(), $build->getErrorOutput());
        self::assertSame("claimed\nwaiting\nidle\n", $deploy->getOutput(), $deploy->getErrorOutput());
        self::assertSame(1, $this->heldSlots());
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    // The deploy reports from inside its final idle read, while it holds the round-start lock, and goes on only on the test's word; it ends only on the next word, so each round is asked at a forced point.
    public function testARoundAskedToStartAfterTheFinalIdleReadIsHeldBackUntilTheDeployEndsAndItsDrainIsLifted(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $deploy = $this->start(['--deploy=+1 hour', '--wait-idle', '--pause-in-the-idle-read', '--until-told'], '/^reading idle\n/m', $word);

        $duringTheRead = $this->runTheFixture(['--start-a-round']);
        $word->write("read\n");
        $deploy->waitUntil(static fn (): bool => 1 === preg_match(self::IDLE, $deploy->getOutput()));
        $afterTheRead = $this->runTheFixture(['--start-a-round']);
        $word->write("done\n");
        $word->close();
        $deploy->wait();
        $afterTheDeploy = $this->runTheFixture(['--start-a-round']);
        $undrain = $this->console(['intakt:undrain']);
        $afterTheLift = $this->runTheFixture(['--start-a-round']);

        self::assertSame("claimed\nreading idle\nidle\n", $deploy->getOutput(), $deploy->getErrorOutput());
        self::assertStringStartsWith('round held back: Another round start is counting', $duringTheRead->getOutput(), $duringTheRead->getErrorOutput());
        self::assertStringStartsWith('round held back: A deploy found the install idle', $afterTheRead->getOutput(), $afterTheRead->getErrorOutput());
        self::assertStringStartsWith('round held back: A deploy found the install idle', $afterTheDeploy->getOutput(), $afterTheDeploy->getErrorOutput());
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame("round started\n", $afterTheLift->getOutput(), $afterTheLift->getErrorOutput());
    }

    // The owner asks for a drain while the deploy still waits for a running build; the build stops and the deploy ends only on the test's words, so the refused drain cannot have taken the deploy's drain from it.
    public function testADrainAskedWhileTheDeployWaitsForABuildIsRefusedAndTheDeploysDrainHoldsRoundsBackAfterItEnds(): void
    {
        $this->migrateTheInstall();
        $buildWord = new InputStream();
        $build = $this->start(['--hold-a-build=running'], '/^running\n/m', $buildWord);
        $deployWord = new InputStream();
        $deploy = $this->start(['--deploy=+1 hour', '--wait-idle', '--until-told'], self::WAITING, $deployWord);

        $drain = $this->console(['intakt:drain', '+3 hours']);
        $buildWord->write("stop\n");
        $buildWord->close();
        $build->wait();
        $deploy->waitUntil(static fn (): bool => 1 === preg_match(self::IDLE, $deploy->getOutput()));
        $whileTheDeployRuns = $this->runTheFixture(['--start-a-round']);
        $deployWord->write("done\n");
        $deployWord->close();
        $deploy->wait();
        $afterTheDeploy = $this->runTheFixture(['--start-a-round']);

        self::assertSame(1, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('The deploy lock is busy', $drain->getOutput());
        self::assertSame("claimed\nwaiting\nidle\n", $deploy->getOutput(), $deploy->getErrorOutput());
        self::assertStringStartsWith('round held back: A deploy found the install idle', $whileTheDeployRuns->getOutput(), $whileTheDeployRuns->getErrorOutput());
        self::assertStringStartsWith('round held back: A deploy found the install idle', $afterTheDeploy->getOutput(), $afterTheDeploy->getErrorOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    // The deploy's command ends only on the test's word, so both refusals come while it surely runs, and the lift comes after them.
    public function testADrainAndAnUndrainAreRefusedWhileTheDeploysCommandRunsAndTheDeploysDrainIsLiftedAtItsEnd(): void
    {
        $this->migrateTheInstall();
        $deploy = $this->deployUntilTold();
        $placed = $this->drainEnd();

        $drain = $this->console(['intakt:drain', '+3 hours']);
        $undrain = $this->console(['intakt:undrain']);
        $afterTheRefusals = $this->drainEnd();
        $this->tellTheCommandToEnd();
        $deploy->wait();

        self::assertSame([1, 1], [$drain->getExitCode(), $undrain->getExitCode()], $drain->getOutput().$undrain->getOutput());
        self::assertStringContainsString('The deploy lock is busy', $this->oneLine($drain->getOutput()));
        self::assertStringContainsString('The deploy lock is busy', $this->oneLine($undrain->getOutput()));
        self::assertSame($placed, $afterTheRefusals);
        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString("the command ends\n", $deploy->getOutput());
        self::assertStringContainsString('the deploy\'s drain is lifted', $this->oneLine($deploy->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
        self::assertFileDoesNotExist($this->markFile());
    }

    public function testASecondDeployIsRefusedWhileTheFirstOnesCommandRunsAndStartsNoCommand(): void
    {
        $this->migrateTheInstall();
        $first = $this->deployUntilTold();
        $placed = $this->drainEnd();
        $mark = (string) file_get_contents($this->markFile());

        $second = $this->deployConsole(['intakt:drain', '--wait', '--', 'touch', $this->directory.'/second-started']);
        $second->run();
        $markAfterTheRefusal = (string) file_get_contents($this->markFile());
        $endAfterTheRefusal = $this->drainEnd();
        $this->tellTheCommandToEnd();
        $first->wait();

        self::assertSame(1, $second->getExitCode(), $second->getOutput());
        self::assertStringContainsString('Another deploy is running', $this->oneLine($second->getOutput()));
        self::assertFileDoesNotExist($this->directory.'/second-started');
        self::assertSame([$placed, $mark], [$endAfterTheRefusal, $markAfterTheRefusal]);
        self::assertSame(0, $first->getExitCode(), $first->getOutput().$first->getErrorOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testUndrainReleasesTheDrainOfADeployKilledWhileItsCommandRan(): void
    {
        $this->migrateTheInstall();
        $this->owner = $this->deployUntilTold();

        $this->killTheOwner();
        $drainsAfterTheKill = $this->drainsInTheDatabase();
        $heldBack = $this->runTheFixture(['--start-a-round']);
        $undrain = $this->console(['intakt:undrain']);
        $afterTheLift = $this->runTheFixture(['--start-a-round']);

        self::assertSame(1, $drainsAfterTheKill);
        self::assertStringStartsWith('round held back: A deploy found the install idle', $heldBack->getOutput(), $heldBack->getErrorOutput());
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
        self::assertSame("round started\n", $afterTheLift->getOutput(), $afterTheLift->getErrorOutput());
    }

    public function testAManualDrainAfterADeployClosedReviewAdmissionKeepsAdmittingRounds(): void
    {
        $this->migrateTheInstall();
        $deploy = $this->runTheFixture(['--deploy=+1 hour', '--wait-idle', '--until-told']);
        self::assertSame("claimed\nidle\n", $deploy->getOutput(), $deploy->getErrorOutput());
        $undrain = $this->console(['intakt:undrain']);
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());

        $drain = $this->console(['intakt:drain', '+2 hours']);
        $round = $this->runTheFixture(['--start-a-round']);

        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertFileDoesNotExist($this->share.'/test/deploy/review-admission-closed');
        self::assertSame("round started\n", $round->getOutput(), $round->getErrorOutput());
    }

    // The deploy ends only on the test's word, so the first drain and the first round come while it still owns the install; the second drain comes after it ended and replaces the deploy's drain.
    public function testADrainRefusedWhileTheDeployRunsTakesItsEndOnceTheDeployEndedAndRoundsStartAgain(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $deploy = $this->start(['--deploy=+1 hour', '--wait-idle', '--until-told'], self::IDLE, $word);

        $refused = $this->console(['intakt:drain', '+3 hours']);
        $whileTheDeployRuns = $this->runTheFixture(['--start-a-round']);
        $word->write("done\n");
        $word->close();
        $deploy->wait();
        $placed = $this->console(['intakt:drain', '+3 hours']);
        $afterTheDeploy = $this->runTheFixture(['--start-a-round']);

        self::assertSame([1, 0], [$refused->getExitCode(), $placed->getExitCode()], $refused->getOutput().$placed->getOutput());
        self::assertStringStartsWith('round held back: A deploy found the install idle', $whileTheDeployRuns->getOutput(), $whileTheDeployRuns->getErrorOutput());
        self::assertSame("round started\n", $afterTheDeploy->getOutput(), $afterTheDeploy->getErrorOutput());
    }

    public function testADeployWhoseIdleReadFailsGivesUpOwnershipAndLeavesItsDrainForUndrain(): void
    {
        $this->migrateTheInstall();
        new PDO('sqlite:'.$this->directory.'/intakt.db')->exec('DROP TABLE build_slot');

        $deploy = $this->runTheFixture(['--deploy=+1 hour', '--wait-idle']);
        $drainsAfterTheFailure = $this->drainsInTheDatabase();
        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertMatchesRegularExpression('/^claimed\nfailed: .*build_slot/', $deploy->getOutput());
        self::assertSame(1, $drainsAfterTheFailure);
        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployIsRefusedAtOnceWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->share = $this->directory.'/a-file/share';
        new Filesystem()->dumpFile($this->directory.'/a-file', 'not a directory');
        $this->migrateTheInstall();

        $deploy = $this->runADeploy('+3 hours');

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringStartsWith('refused: ', $deploy->getOutput());
        self::assertStringContainsString('cannot be checked', $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryIsAFileFromTheStart(): void
    {
        $this->drainTheInstall();
        $this->removeTheLockFolder();
        new Filesystem()->dumpFile($this->share.'/test/deploy', 'not a directory');

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->drainTheInstall();
        new Filesystem()->remove($this->share.'/test');
        new Filesystem()->dumpFile($this->share.'/test', 'not a directory');

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockPathIsAFifoWithNoReader(): void
    {
        $this->drainTheInstall();
        $this->removeTheLockFolder();
        new Filesystem()->mkdir($this->share.'/test/deploy');
        self::assertTrue(posix_mkfifo($this->share.'/test/deploy/intakt-deploy.lock', 0600));

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-drain-'.bin2hex(random_bytes(6));
        $this->share = $this->directory.'/share';
        new Filesystem()->mkdir($this->directory);
    }

    protected function tearDown(): void
    {
        if (null !== $this->child) {
            posix_kill($this->child, self::SIGKILL);
        }

        foreach ($this->processes as $process) {
            $process->stop(0, self::SIGKILL);
        }

        new Filesystem()->remove($this->directory);
    }

    private function drainTheInstall(): void
    {
        $this->migrateTheInstall();
        $drain = $this->console(['intakt:drain', '+2 hours']);
        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    // The drain made the lock folder and its file, and a test that plants a broken lock path needs the path free again.
    private function removeTheLockFolder(): void
    {
        new Filesystem()->remove($this->share.'/test/deploy');
    }

    /**
     * @param list<string> $arguments
     */
    private function startTheOwner(array $arguments): void
    {
        $this->owner = $this->start($arguments, [] === $arguments ? self::CLAIMED : '/^child (\d+)\n/m');

        if (1 === preg_match('/^child (\d+)$/m', $this->owner->getOutput(), $match)) {
            $this->child = (int) $match[1];
        }
    }

    /**
     * @param list<string> $arguments
     */
    private function console(array $arguments): Process
    {
        $process = new Process([$this->php(), 'bin/console', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
    }

    // The deploy command itself, through the console; it returns once the deploy's command reports that it runs, so the install is idle, drained and held by the deploy.
    private function deployUntilTold(): Process
    {
        return $this->started(
            $this->deployConsole(['intakt:drain', '--wait', '--', $this->php(), __DIR__.'/Fixtures/deploy-command.php', 'run-until-told', $this->word()]),
            '/^the command runs\n/m',
        );
    }

    /**
     * @param list<string> $arguments
     */
    private function deployConsole(array $arguments): Process
    {
        return new Process([$this->php(), __DIR__.'/Fixtures/deploy-console.php', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
    }

    private function word(): string
    {
        return $this->directory.'/the-command-may-end';
    }

    private function tellTheCommandToEnd(): void
    {
        new Filesystem()->touch($this->word());
    }

    private function markFile(): string
    {
        return $this->share.'/test/deploy/review-admission-closed';
    }

    // Joined, because SymfonyStyle wraps its blocks at the terminal width and a phrase may span two lines.
    private function oneLine(string $output): string
    {
        return (string) preg_replace('/\s+/', ' ', $output);
    }

    private function drainsInTheDatabase(): int
    {
        $count = new PDO('sqlite:'.$this->directory.'/intakt.db')->query("SELECT COUNT(*) FROM budget_owner_hold WHERE hold = 'drain'");
        self::assertNotFalse($count);

        return (int) $count->fetchColumn();
    }

    private function migrateTheInstall(): void
    {
        $migrate = $this->console(['doctrine:migrations:migrate', '--no-interaction']);
        self::assertSame(0, $migrate->getExitCode(), $migrate->getOutput());
    }

    private function startADeploy(string $end): Process
    {
        return $this->start(['--deploy='.$end], self::CLAIMED);
    }

    private function drainEnd(): string
    {
        $end = new PDO('sqlite:'.$this->directory.'/intakt.db')->query("SELECT until FROM budget_owner_hold WHERE hold = 'drain'");
        self::assertNotFalse($end);
        $until = $end->fetchColumn();
        self::assertIsString($until);

        return $until;
    }

    private function killTheOwner(): void
    {
        self::assertNotNull($this->owner);
        $this->owner->signal(self::SIGKILL);
        $this->owner->wait();
        self::assertFalse($this->owner->isRunning());
    }

    private function runADeploy(string $end): Process
    {
        return $this->runTheFixture(['--deploy='.$end]);
    }

    /**
     * @param list<string> $arguments
     */
    private function runTheFixture(array $arguments): Process
    {
        $process = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
    }

    private function heldSlots(): int
    {
        $count = new PDO('sqlite:'.$this->directory.'/intakt.db')->query('SELECT COUNT(*) FROM build_slot WHERE task IS NOT NULL');
        self::assertNotFalse($count);

        return (int) $count->fetchColumn();
    }

    /**
     * @param list<string> $arguments
     */
    private function start(array $arguments, string $ready, ?InputStream $input = null): Process
    {
        return $this->started(new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', ...$arguments], dirname(__DIR__, 5), $this->environment(), $input, self::SECONDS_TO_WAIT), $ready);
    }

    private function started(Process $process, string $ready): Process
    {
        $this->processes[] = $process;
        $process->start();
        $process->waitUntil(static fn (): bool => 1 === preg_match($ready, $process->getOutput()));
        self::assertMatchesRegularExpression($ready, $process->getOutput(), $process->getErrorOutput());

        return $process;
    }

    private function php(): string
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);

        return $php;
    }

    /**
     * @return array<string, string>
     */
    private function environment(): array
    {
        return [
            'APP_ENV' => 'test',
            'APP_DEBUG' => '0',
            'DATABASE_URL' => 'sqlite:///'.$this->directory.'/intakt.db',
            'APP_CACHE_DIR' => $this->directory.'/cache',
            'APP_LOG_DIR' => $this->directory.'/log',
            'APP_SHARE_DIR' => $this->share,
        ];
    }
}
