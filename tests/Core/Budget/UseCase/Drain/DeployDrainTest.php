<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployRoundGate;
use Intakt\Core\Budget\Infrastructure\RoundOpening;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use Intakt\Core\Budget\UseCase\Drain\DeployStop;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Budget\UseCase\Drain\DrainedDeploy;
use Intakt\Core\Budget\UseCase\Drain\DrainInput;
use Intakt\Core\Budget\UseCase\Drain\MarkedProcesses;
use Intakt\Core\Budget\UseCase\Undrain\UndrainCommand;
use Intakt\Tests\Support\Log\AssertsLoggedErrors;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\LogLevel;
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
#[CoversClass(DrainInput::class)]
#[CoversClass(DrainedDeploy::class)]
#[CoversClass(DeployIdle::class)]
#[CoversClass(DeployProcesses::class)]
#[CoversClass(MarkedProcesses::class)]
#[CoversClass(DeployRun::class)]
#[CoversClass(DeployStop::class)]
#[CoversClass(DeployRoundGate::class)]
#[CoversClass(RoundOpening::class)]
final class DeployDrainTest extends TestCase
{
    use AssertsLoggedErrors;

    private const int SECONDS_TO_WAIT = 60;

    private const int SIGKILL = 9;

    private const int SIGTERM = 15;

    // Run as the deploy command: it prints the arguments it got after the database path and the drains it sees, so the test proves both the literal pass-through and that the command runs under the drain.
    private const string REPORT_THE_DRAIN = '$drains = new PDO("sqlite:".$argv[1])->query("SELECT COUNT(*) FROM budget_owner_hold WHERE hold = \'drain\'")->fetchColumn(); echo json_encode(array_slice($argv, 2)), " drains=", $drains, "\n";';

    private const string CLAIMED = '/^claimed\n/m';

    private const string WAITING = '/^waiting\n/m';

    private string $directory;

    private string $share;

    private ?Process $owner = null;

    /** @var list<Process> */
    private array $processes = [];

    private ?int $child = null;

    /** @var list<int> */
    private array $children = [];

    public function testUndrainLeavesTheDrainOfALiveDeployInPlace(): void
    {
        $this->drainTheInstall();
        $this->startTheOwner([]);

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('A deploy is running', $this->oneLine($undrain->getOutput()));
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
        self::assertStringContainsString('A deploy is running', $this->oneLine($undrain->getOutput()));
        self::assertSame($placed, $this->drainEnd());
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
        new Filesystem()->remove($this->share.'/test/deploy');
        new Filesystem()->dumpFile($this->share.'/test/deploy', 'not a directory');

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockDirectoryCannotBeMade(): void
    {
        $this->drainTheInstall();
        // The compiled container keeps the share directory it was built with, so its cache goes with the change.
        $this->share = $this->directory.'/a-file/share';
        new Filesystem()->remove($this->directory.'/cache');
        new Filesystem()->dumpFile($this->directory.'/a-file', 'not a directory');
        $drain = $this->console(['intakt:drain', '+5 hours']);
        self::assertSame(1, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($drain->getOutput()));

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testUndrainLeavesTheDrainInPlaceWhenTheLockPathIsAFifoWithNoReader(): void
    {
        $this->drainTheInstall();
        new Filesystem()->remove($this->share.'/test/deploy/intakt-deploy.lock');
        self::assertTrue(posix_mkfifo($this->share.'/test/deploy/intakt-deploy.lock', 0600));

        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(1, $undrain->getExitCode(), $undrain->getOutput());
        self::assertStringContainsString('cannot be checked', $this->oneLine($undrain->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    public function testAnIdleDeployRunsItsCommandWithLiteralArgumentsUnderItsDrainAndLiftsIt(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '--', $this->php(), '-r', self::REPORT_THE_DRAIN, $this->directory.'/intakt.db', '$HOME', 'a b', '*', '--wait']);

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString('["$HOME","a b","*","--wait"] drains=1', $deploy->getOutput());
        self::assertStringContainsString('The deploy\'s drain is lifted.', $this->oneLine($deploy->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployCommandThatFailsReturnsItsExitStatusAndLiftsTheDrain(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'sh', '-c', 'echo half-done >&2; exit 3']);

        self::assertSame(3, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString('half-done', $deploy->getErrorOutput());
        self::assertStringContainsString('exited with 3', $this->oneLine($deploy->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployCommandThatCannotStartLiftsTheDrain(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '--', $this->directory.'/no-such-command']);

        self::assertSame(127, $deploy->getExitCode(), $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployWithoutACommandIsRefusedBeforeItDrains(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString('Name the deploy command after --', $this->oneLine($deploy->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADrainWithACommandButWithoutWaitIsRefusedBeforeItDrains(): void
    {
        $this->migrateTheInstall();

        $drain = $this->console(['intakt:drain', '+2 hours', 'deploy.sh']);

        self::assertSame(1, $drain->getExitCode(), $drain->getOutput());
        self::assertStringContainsString('A command needs --wait', $this->oneLine($drain->getOutput()));
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployCommandGivenWithoutTheSeparatorIsRefusedBeforeItDrains(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', 'echo', 'deployed']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString('Name the deploy command after --', $this->oneLine($deploy->getOutput()));
        self::assertStringNotContainsString('deployed', $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testAnEndGivenBeforeTheSeparatorIsRefusedInsteadOfRunAsTheCommand(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '+2 hours', '--', 'echo', 'deployed']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString('with nothing between --wait and --', $this->oneLine($deploy->getOutput()));
        self::assertStringNotContainsString('deployed', $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployRunsAProgramWhoseNameStartsWithADash(): void
    {
        $this->migrateTheInstall();
        $bin = $this->directory.'/bin';
        new Filesystem()->dumpFile($bin.'/--version', "#!/bin/sh\necho \"dash-named program ran\"\n");
        new Filesystem()->chmod($bin.'/--version', 0o755);

        $deploy = $this->console(['intakt:drain', '--wait', '--', '--version'], ['PATH' => $bin.':'.getenv('PATH')]);

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString("dash-named program ran\n", $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    // A word shaped like an assignment is the program's name, because env would read it as NAME=value, print the whole environment and run nothing.
    public function testADeployRunsAProgramWhoseNameLooksLikeAnAssignmentInsteadOfPrintingTheEnvironment(): void
    {
        $this->migrateTheInstall();
        $bin = $this->directory.'/bin';
        new Filesystem()->dumpFile($bin.'/RELEASE=production', "#!/bin/sh\necho \"assignment-named program ran\"\n");
        new Filesystem()->chmod($bin.'/RELEASE=production', 0o755);

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'RELEASE=production'], ['PATH' => $bin.':'.getenv('PATH')]);

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString("assignment-named program ran\n", $deploy->getOutput());
        self::assertStringNotContainsString(MarkedProcesses::MARK, $deploy->getOutput());
        self::assertStringNotContainsString('DATABASE_URL', $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADatabaseFailureWhileTheDeployWaitsForAnIdleInstallLiftsItsDrain(): void
    {
        $this->migrateTheInstall();
        new PDO('sqlite:'.$this->directory.'/intakt.db')->exec('DROP TABLE build_slot');

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'echo', 'deployed']);

        self::assertNotSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertLoggedError(LogLevel::CRITICAL, 'Error thrown while running command "intakt:drain --wait -- echo deployed". Message: "An exception occurred while executing a query: SQLSTATE[HY000]: General error: 1 no such table: build_slot"');
        self::assertStringContainsString('Draining until', $this->oneLine($deploy->getOutput()));
        self::assertStringNotContainsString('deployed', $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    // The command and its child ignore SIGTERM, and the deadline passes only once the command has made its file, so only SIGKILL at the deadline can end them.
    public function testADeployCommandPastItsDeadlineIsEndedWithEveryProcessItStartedAndLiftsTheDrain(): void
    {
        $this->migrateTheInstall();
        $started = $this->directory.'/started';

        $deploy = $this->supervisedDeploy(['--jump-when='.$started, '--', 'sh', '-c', 'trap "" TERM; sleep 600 & echo "child $!"; echo "leader $$"; touch "$0"; wait', $started]);
        $this->children = $this->pidsIn($deploy->getOutput());

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString('The deploy ran out of time', $this->oneLine($deploy->getOutput()));
        self::assertCount(2, $this->children);
        foreach ($this->children as $child) {
            self::assertFalse($this->runs($child), sprintf('Process %d of the deploy should have ended.', $child));
        }
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployProcessThatOutlivesSigkillKeepsTheDrainAndIsNamed(): void
    {
        $this->migrateTheInstall();
        $table = $this->directory.'/proc';
        new Filesystem()->mkdir($table);

        $deploy = $this->supervisedDeploy(['--table='.$table, '--', 'sh', '-c', 'mkdir "$0/2147483646" && printf "2147483646 (ghost) S 1 1 1\n" > "$0/2147483646/stat" && printf "%s=%s" '.MarkedProcesses::MARK.' "$'.MarkedProcesses::MARK.'" > "$0/2147483646/environ"', $table]);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringContainsString('Processes of the deploy still run after SIGKILL (2147483646), so the drain stays.', $this->oneLine($deploy->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
    }

    // The leader exits at once and its child clears its environment, so only the group id recorded before the command ran can find that child.
    public function testADeployWhoseCommandExitsAtOnceEndsTheChildItLeftInItsGroup(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'sh', '-c', 'env -i sleep 600 & echo "child $!"']);
        $this->children = $this->pidsIn($deploy->getOutput());

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertCount(1, $this->children);
        self::assertFalse($this->runs($this->children[0]), 'The child left in the deploy\'s group should have ended.');
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testAManualDrainIsRefusedWhileADeployRunsAndTheDeployLiftsOnlyItsOwnDrainAtItsEnd(): void
    {
        $this->migrateTheInstall();
        $done = $this->directory.'/deploy-may-end';
        $deploy = $this->startTheConsole(['intakt:drain', '--wait', '--', 'sh', '-c', 'echo "running $$"; while [ ! -e "$1" ]; do sleep 0.1; done', 'deploy', $done], '/^running \d+$/m');
        $this->owner = $deploy;
        $placed = $this->drainEnd();

        $manual = $this->console(['intakt:drain', '+5 hours']);

        self::assertSame(1, $manual->getExitCode(), $manual->getOutput());
        self::assertStringContainsString('A deploy is running', $this->oneLine($manual->getOutput()));
        self::assertSame($placed, $this->drainEnd());

        touch($done);
        $deploy->wait();

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testADeployWaitsForARunningBuildAndRunsOnceThatBuildEnded(): void
    {
        $this->migrateTheInstall();
        $this->fixture('--hold-a-build');
        $word = new InputStream();
        $build = $this->start(['--run-the-builds', '--until-told'], '/^building\n/m', $word);
        $deploy = $this->startTheConsole(['intakt:drain', '--wait', '--', 'echo', 'deployed'], '/Waiting for 1 build\(s\) and 0 review round\(s\)/');
        self::assertStringNotContainsString('deployed', $deploy->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());

        $word->write("done\n");
        $word->close();
        $build->wait();
        $deploy->wait();

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("deployed\n", $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    // Claimed by the fixture without a build, because a parked rework (which queues none) or a build still in the queue leaves its slot held that way.
    public function testAHeldClaimWithoutARunningBuildLeavesTheInstallIdle(): void
    {
        $this->migrateTheInstall();
        $this->fixture('--hold-a-build');

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'echo', 'deployed']);

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringNotContainsString('Waiting for', $deploy->getOutput());
        self::assertStringContainsString("deployed\n", $deploy->getOutput());
    }

    // The deploy command itself starts the held claim's build as a worker would, so the start falls inside the command for certain.
    public function testABuildOfAHeldClaimCannotStartWhileTheDeployCommandRunsAndStartsOnceTheDeployEnded(): void
    {
        $this->migrateTheInstall();
        $this->fixture('--hold-a-build');

        $deploy = $this->console(['intakt:drain', '--wait', '--', $this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--run-the-builds']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("build start refused\n", $deploy->getOutput());
        $this->fixture('--run-the-builds');
    }

    public function testADrainPlacedBeforeTheDeployKeepsItsLaterEndThroughTheDeployAndStaysAfterIt(): void
    {
        $this->migrateTheInstall();
        $drain = $this->console(['intakt:drain', '+3 hours']);
        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        $placed = $this->drainEnd();

        $this->startARunningDeploy();
        self::assertSame($placed, $this->drainEnd());
        self::assertNotNull($this->owner);
        $this->owner->signal(self::SIGTERM);
        $this->owner->wait();

        self::assertSame(128 + self::SIGTERM, $this->owner->getExitCode(), $this->owner->getOutput());
        self::assertStringContainsString('the drain placed before it stays until', $this->oneLine($this->owner->getOutput()));
        self::assertSame(1, $this->drainsInTheDatabase());
        self::assertSame($placed, $this->drainEnd());
    }

    public function testADrainPlacedBeforeTheDeployThatEndsSoonerIsPutBackWithItsOwnEndAfterTheDeploy(): void
    {
        $this->migrateTheInstall();
        $drain = $this->console(['intakt:drain', '+1 hour']);
        self::assertSame(0, $drain->getExitCode(), $drain->getOutput());
        $placed = $this->drainEnd();

        $deploy = $this->console(['intakt:drain', '--wait', '--', 'echo', 'deployed']);

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("deployed\n", $deploy->getOutput());
        self::assertSame($placed, $this->drainEnd());
    }

    // The round holds its admission until the test's word, so the deploy finds the install idle while the round is still being recorded: the order a round admitted just before the count would take.
    public function testARoundAdmittedBeforeTheDeployClosedRoundStartsIsWaitedForBeforeTheCommandRuns(): void
    {
        $this->migrateTheInstall();
        $word = new InputStream();
        $round = $this->start(['--start-a-round', '--until-told'], '/^admitting\n/m', $word);
        $deploy = $this->startTheConsole(['intakt:drain', '--wait', '--', 'echo', 'deployed'], '/A review round is opening/');

        $word->write("go\n");
        $word->close();
        $round->wait();
        self::assertSame(0, $round->getExitCode(), $round->getOutput().$round->getErrorOutput());
        $deploy->waitUntil(static fn (): bool => 1 === preg_match('/Waiting for 0 build\(s\) and 1 review round\(s\)/', $deploy->getOutput()));
        self::assertStringNotContainsString("deployed\n", $deploy->getOutput());

        $this->fixture('--judge-the-round');
        $deploy->wait();

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("deployed\n", $deploy->getOutput());
    }

    // The deploy command itself asks for the round, so the start falls after the deploy's last idle count for certain; the same start succeeds once the deploy ended.
    public function testARoundAskedToStartAfterTheLastIdleCountIsRefusedUntilTheDeployEnded(): void
    {
        $this->migrateTheInstall();

        $deploy = $this->console(['intakt:drain', '--wait', '--', $this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--start-a-round']);

        self::assertSame(1, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("round refused: draining\n", $deploy->getOutput());
        $this->fixture('--start-a-round');
    }

    public function testADeployWaitsForAReviewRoundInProgressAndRunsOnceItIsJudged(): void
    {
        $this->migrateTheInstall();
        $this->fixture('--start-a-round');
        $deploy = $this->startTheConsole(['intakt:drain', '--wait', '--', 'echo', 'deployed'], '/Waiting for 0 build\(s\) and 1 review round\(s\)/');
        self::assertStringNotContainsString('deployed', $deploy->getOutput());

        $this->fixture('--judge-the-round');
        $deploy->wait();

        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString("deployed\n", $deploy->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testAStoppedDeployEndsItsProcessGroupAndAMarkedDetachedChildBeforeItLiftsTheDrain(): void
    {
        $this->migrateTheInstall();
        $deploy = $this->startTheConsole(['intakt:drain', '--wait', '--', 'sh', '-c', 'setsid sleep 600 & echo "detached $!"; env -i sleep 600 & echo "cleared $!"; sleep 600'], '/^cleared \d+$/m');
        $this->children = $this->pidsIn($deploy->getOutput());
        self::assertCount(2, $this->children);

        $deploy->signal(self::SIGTERM);
        $deploy->wait();

        self::assertSame(128 + self::SIGTERM, $deploy->getExitCode(), $deploy->getOutput());
        self::assertStringContainsString('stopped by signal 15', $this->oneLine($deploy->getOutput()));
        foreach ($this->children as $child) {
            self::assertFalse($this->runs($child), sprintf('Process %d of the deploy should have ended.', $child));
        }
        self::assertSame(0, $this->drainsInTheDatabase());
    }

    public function testASecondDeployIsRefusedBeforeItRunsWhileTheFirstRuns(): void
    {
        $this->migrateTheInstall();
        $this->startARunningDeploy();
        $placed = $this->drainEnd();

        $second = $this->console(['intakt:drain', '--wait', '--', 'echo', 'second deploy ran']);

        self::assertSame(1, $second->getExitCode(), $second->getOutput());
        self::assertStringContainsString('Another deploy is running', $this->oneLine($second->getOutput()));
        self::assertStringNotContainsString('second deploy ran', $second->getOutput());
        self::assertSame($placed, $this->drainEnd());
    }

    public function testUndrainRefusesWhileTheDeployRunsAndLiftsItsDrainOnceTheDeployIsKilled(): void
    {
        $this->migrateTheInstall();
        $this->startARunningDeploy();
        $refused = $this->console(['intakt:undrain']);
        self::assertSame(1, $refused->getExitCode(), $refused->getOutput());
        self::assertSame(1, $this->drainsInTheDatabase());

        $this->killTheOwner();
        $undrain = $this->console(['intakt:undrain']);

        self::assertSame(0, $undrain->getExitCode(), $undrain->getOutput());
        self::assertSame(0, $this->drainsInTheDatabase());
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

        foreach ($this->children as $child) {
            posix_kill($child, self::SIGKILL);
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
     * @param list<string>          $arguments
     * @param array<string, string> $environment
     */
    private function console(array $arguments, array $environment = []): Process
    {
        $process = new Process([$this->php(), 'bin/console', ...$arguments], dirname(__DIR__, 5), [...$this->environment(), ...$environment], timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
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

    /**
     * @param list<string> $arguments
     */
    private function supervisedDeploy(array $arguments): Process
    {
        $process = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--drain-and-deploy', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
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
        $process = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--deploy='.$end], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
    }

    /**
     * @param list<string> $arguments
     */
    private function start(array $arguments, string $ready, ?InputStream $input = null): Process
    {
        $process = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', ...$arguments], dirname(__DIR__, 5), $this->environment(), $input, self::SECONDS_TO_WAIT);
        $this->processes[] = $process;
        $process->start();
        $process->waitUntil(static fn (): bool => 1 === preg_match($ready, $process->getOutput()));
        self::assertMatchesRegularExpression($ready, $process->getOutput(), $process->getErrorOutput());

        return $process;
    }

    private function fixture(string $role): void
    {
        $process = new Process([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', $role], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $process->run();
        self::assertSame(0, $process->getExitCode(), $process->getOutput().$process->getErrorOutput());
    }

    /**
     * @param list<string> $arguments
     */
    private function startTheConsole(array $arguments, string $ready): Process
    {
        $process = new Process([$this->php(), 'bin/console', ...$arguments], dirname(__DIR__, 5), $this->environment(), timeout: self::SECONDS_TO_WAIT);
        $this->processes[] = $process;
        $process->start();
        $process->waitUntil(static fn (): bool => 1 === preg_match($ready, $process->getOutput()));
        self::assertMatchesRegularExpression($ready, $process->getOutput(), $process->getErrorOutput());

        return $process;
    }

    /**
     * @return list<int>
     */
    private function pidsIn(string $output): array
    {
        preg_match_all('/^[a-z]+ (\d+)$/m', $output, $matches);

        return array_map(intval(...), $matches[1]);
    }

    // A zombie counts as ended, because it waits only for whoever reaps it and holds nothing of the deploy.
    private function runs(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && !in_array(explode(' ', substr($stat, (int) strrpos($stat, ')') + 2))[0], ['Z', 'X'], true);
    }

    // A deploy whose command runs until it is stopped; the command reports its pid after the exec, so tearDown can end it if the test killed the deploy.
    private function startARunningDeploy(): void
    {
        $this->owner = $this->startTheConsole(['intakt:drain', '--wait', '--', 'sh', '-c', 'echo "running $$"; exec sleep 600'], '/^running \d+$/m');
        $this->children = $this->pidsIn($this->owner->getOutput());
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
