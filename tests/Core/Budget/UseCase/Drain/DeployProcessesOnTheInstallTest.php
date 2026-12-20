<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DeployLaunch;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessFinding;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessScan;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessStatus;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessTable;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use Intakt\Core\Budget\UseCase\Drain\DeployScan;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// The supervisor runs in a separate process of a migrated SQLite install, after the deploy's claim and idle check, as the deploy command will run it; each stand-in reports before it exits, so the test reads what it saw instead of racing it.
#[CoversClass(DeployProcesses::class)]
#[CoversClass(DeployGroupCleanup::class)]
#[CoversClass(DeployRun::class)]
#[CoversClass(DeployEnd::class)]
#[CoversClass(DeployLaunch::class)]
#[CoversClass(DeployProcessScan::class)]
#[CoversClass(DeployProcessTable::class)]
#[CoversClass(DeployProcessStatus::class)]
#[CoversClass(DeployProcessFinding::class)]
#[CoversClass(DeployScan::class)]
final class DeployProcessesOnTheInstallTest extends TestCase
{
    private const int SECONDS_TO_WAIT = 60;

    private const int SIGKILL = 9;

    private const string DEPLOYED = '/^deployed (\S+) group (\d+) marker ([0-9a-f]{32})$/m';

    private string $directory;

    /**
     * @var list<int>
     */
    private array $children = [];

    public function testADeployRunsInASessionAndGroupOfItsOwnWithTheMarkerInItsInheritedEnvironment(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'report']);

        [$end, $group, $marker] = $this->deployed($deploy);
        if (1 !== preg_match('/^report (\d+) (\d+) (\d+) (\S+) (\S+)$/m', $deploy->getOutput(), $seen)) {
            self::fail($deploy->getOutput());
        }

        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertSame([$group, $group, $group], [(int) $seen[1], (int) $seen[2], (int) $seen[3]], 'The command should lead its own session and group.');
        self::assertNotSame(posix_getsid(0), (int) $seen[2]);
        self::assertSame([$marker, 'test'], [$seen[4], $seen[5]]);
    }

    // The leader prints its child's pid only once the child runs and exits right after, and the child sleeps until the cleanup stops it, so it is surely present when the leader exits.
    public function testAChildLeftInTheGroupIsStoppedBeforeTheSuccessIsReturned(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child']);

        $child = $this->pidAfter('child', $deploy);
        [$end, $group] = $this->deployed($deploy);

        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertFalse(posix_kill($group, 0), 'The leader should have exited.');
        self::assertFalse($this->isLive($child), 'The child should be gone when the result is returned.');
    }

    public function testAChildLeftByAFailedLeaderIsStoppedAndTheFailureIsKept(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child', 'fail']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
        self::assertFalse($this->isLive($child));
    }

    public function testAChildLeftByASignaledLeaderIsStoppedAndTheFailureIsKept(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child', 'signal']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
        self::assertFalse($this->isLive($child));
    }

    // The child reports only once its SIGTERM handler is installed and survives SIGTERM, so a cleanup without SIGKILL ends not cleaned up and one that sends SIGKILL first leaves no record of SIGTERM.
    public function testAChildThatSurvivesSigtermGetsItAndIsThenKilledBeforeTheResult(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child-that-survives-sigterm', $this->directory.'/sigterm']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertFalse($this->isLive($child), 'The child should be gone when the result is returned.');
        self::assertStringEqualsFile($this->directory.'/sigterm', "SIGTERM\n", 'The child should have received SIGTERM once before it was killed.');
    }

    // The parent holds the member unreaped outside the group until the test kills it after the result, and the leader exits only after it has seen the state Z, so a check by signal zero finds the member and fails.
    public function testAGroupWhoseOnlyMemberIsAZombieCountsAsGone(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-zombie']);

        $seen = $this->matched('/^holder (\d+) zombie (\d+)$/m', $deploy);

        $holder = (int) $seen[1];
        $zombie = (int) $seen[2];
        [$end, $group] = $this->deployed($deploy);

        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertSame('Z', $this->stateOf($zombie), 'The member should still be a zombie when the result is returned.');
        self::assertNotSame($group, posix_getpgid($holder), 'The parent should be outside the group.');
        self::assertTrue($this->isLive($holder));
        self::assertFalse($this->isLive($zombie));
    }

    // The child reports only once it leads a session of its own, so the group signal cannot reach it and only its marker can find it; it is never signaled, so it still runs after the deadline.
    public function testAMarkedChildInASessionOfItsOwnIsLeftRunningAndEndsNotCleanedUp(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-detached-child']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame((string) $child, $this->matched('/^session (\d+)$/m', $deploy)[1], 'The child should lead a session of its own.');
        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertTrue($this->isLive($child), 'A process outside the group should never be signaled.');
    }

    // The child sleeps for 2 seconds, well past the leader's exit and well before the deadline, so a cleanup that did not wait for it returns while it still runs.
    public function testAMarkedChildInASessionOfItsOwnThatEndsBeforeTheDeadlineLetsTheCleanupSucceed(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-detached-child', '2']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertFalse($this->isLive($child), 'The cleanup should end only once the child has ended.');
    }

    public function testAChildThatClearsItsEnvironmentAndMovesToAnotherGroupOfTheSessionIsFoundAndEndsNotCleanedUp(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-regrouped-child']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame([(string) $child, '0'], array_slice($this->matched('/^regrouped (\d+) with (\d+) variables$/m', $deploy), 1), 'The child should lead its own group with no environment.');
        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertTrue($this->isLive($child), 'A process outside the group should never be signaled.');
    }

    // Its environment holds the marker inside another variable and with a longer value, so a match on anything but a whole entry stops it.
    public function testADetachedChildWithoutTheExactMarkerEntrySurvivesTheCleanup(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-child-with-another-marker']);
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertTrue($this->isLive($child), 'A process the deploy did not mark should be left alone.');
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function processesWhoseEnvironmentNeedNotBeRead(): iterable
    {
        yield 'one listed just before the launch' => [['unreadable-environment'], 'unreadable-environment'];
        yield 'one that started before the newest process listed just before the launch' => [['newer-listed'], 'unreadable-environment'];
        yield 'one of another user' => [[], 'unreadable-environment-of-another-user'];
    }

    // The same entry written only after the launch, of this user, ends not cleaned up (see membersTheCleanupCannotShowToBeGone()), so each case shows what lets the cleanup leave it.
    /**
     * @param list<string> $before
     */
    #[DataProvider('processesWhoseEnvironmentNeedNotBeRead')]
    public function testAProcessWhoseEnvironmentCannotBeReadDoesNotHoldTheCleanupWhenItCannotBeTheDeploys(array $before, string $members): void
    {
        foreach ($before as $listed) {
            $written = $this->onTheInstall([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', $listed], []);
            self::assertSame(0, $written->getExitCode(), $written->getErrorOutput());
        }

        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', $members],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc'],
        );

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function membersTheCleanupCannotShowToBeGone(): iterable
    {
        yield 'a process started after the launch whose environment cannot be read' => ['unreadable-environment'];
        yield 'a live member' => ['live'];
        yield 'a member whose status cannot be read' => ['unreadable'];
        yield 'a zombie next to a live member' => ['zombie-and-live'];
        yield 'a process table that cannot be listed' => ['unlistable'];
    }

    #[DataProvider('membersTheCleanupCannotShowToBeGone')]
    public function testAGroupNotShownToBeGoneAtTheDeadlineEndsAsNotCleanedUp(string $members): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', $members],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        $moved = $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy);
        self::assertGreaterThanOrEqual(10, (int) $moved[1], 'The cleanup should have kept scanning until its deadline.');
    }

    // An empty process table forces a scan that finds the group gone right after each SIGKILL, and the kernel refuses every SIGKILL as for a member the user may not signal, so a cleanup that ignores the refusal trusts that scan and ends succeeded.
    public function testAGroupKillTheKernelRefusedIsNotTrustedAndEndsAsNotCleanedUp(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'none'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-kill-refused'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    // The group's only member is a zombie the user may not signal while the group SIGKILL succeeds for the others, because that forces the order of a member the kill skipped that forked after the listing and exited before its read; a cleanup that trusts any zombie ends succeeded while that member's child may run.
    public function testAZombieTheGroupKillCouldNotReachIsNotTrustedAndEndsAsNotCleanedUp(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'zombie'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-refused=4242'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    // The listed member has no folder to read while a signal-zero kill to it is refused, which forces the order of a live process whose metadata cannot be read next to a group kill that skipped it; a cleanup that takes a missing folder for a gone process ends succeeded.
    public function testAListedMemberWithoutAReadableFolderIsNotTrustedAndEndsAsNotCleanedUp(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'listed-without-folder'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-refused=4242'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    // The live member vanishes only once the clock reaches the deadline, so the first scan that finds the group gone comes after it; a cleanup that starts a round after its last pause without a look at the clock ends succeeded.
    public function testAGroupFirstGoneAfterTheDeadlineEndsAsNotCleanedUp(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'live'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-gone-at-the-deadline'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('10', $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1], 'The last pause should end at the deadline.');
    }

    // Listings alternate between empty and a live member, so the scan before each SIGKILL finds the group gone and the confirming scan after it finds it present; a cleanup that checks its clock only on a present group's wait sends SIGKILL after SIGKILL without a pause and never reaches its deadline.
    public function testScansThatAlternateBetweenGoneAndPresentStillPauseAndEndAtTheDeadline(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'live'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-alternating'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
        self::assertSame('1', $this->matched('/^most group kills at one clock time (\d+)$/m', $deploy)[1], 'Each SIGKILL should be followed by a pause.');
    }

    // Every other listing of the real table is empty, as one taken before a detached leader forked its child, so a scan that finds nothing must not end the cleanup while the marked child, in a session of its own, still runs.
    public function testAnEmptyScanDoesNotEndTheCleanupWhileAMarkedDetachedChildRuns(): void
    {
        // The listing counter lives beside the table, which /proc itself cannot hold.
        symlink('/proc', $this->directory.'/proc');
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-detached-child'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-alternating'],
        );
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertTrue($this->isLive($child), 'A process outside the group should never be signaled.');
    }

    // An empty process table next to a live child in the group forces the order of a member that forked after the listing and exited before its read, because a real race cannot be timed; a cleanup that trusts that scan leaves the child running.
    public function testAMemberTheListingMissedIsKilledBeforeTheGroupCountsAsGone(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'hide-a-live-child', $this->directory.'/proc'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc'],
        );
        $child = $this->pidAfter('child', $deploy);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertTrue($this->isGoneWithinSeconds($child, 5), 'The group kill should have stopped the child the listing missed.');
    }

    public function testACommandNamedLikeAnOptionRunsAsTheDeployCommand(): void
    {
        new Filesystem()->dumpFile($this->directory.'/bin/--version', "#!/bin/sh\necho 'the stand-in named --version ran'\n");
        new Filesystem()->chmod($this->directory.'/bin/--version', 0755);

        $deploy = $this->deploy(['--version'], ['PATH' => $this->directory.'/bin:'.getenv('PATH')]);

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertStringContainsString('the stand-in named --version ran', $deploy->getOutput());
    }

    public function testACommandThatCannotBeStartedEndsTheDeployAsFailed(): void
    {
        $deploy = $this->deploy(['intakt-no-such-deploy-command']);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
        self::assertStringContainsString('intakt-no-such-deploy-command', $deploy->getOutput());
    }

    public function testACommandThatExitsNonZeroEndsTheDeployAsFailed(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fail', '3']);

        self::assertSame(DeployEnd::Failed->value, $this->deployed($deploy)[0]);
    }

    public function testALeaderEndedByASignalEndsTheDeployAsFailedAndKeepsItsGroup(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'signal']);

        [$end, $group, $marker] = $this->deployed($deploy);

        self::assertSame(DeployEnd::Failed->value, $end);
        self::assertGreaterThan(0, $group);
        self::assertNotSame('', $marker);
    }

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir().'/intakt-deploy-processes-'.bin2hex(random_bytes(6));
        new Filesystem()->mkdir($this->directory);
        $migrate = $this->onTheInstall([$this->php(), 'bin/console', 'doctrine:migrations:migrate', '--no-interaction'], []);
        self::assertSame(0, $migrate->getExitCode(), $migrate->getOutput());
    }

    protected function tearDown(): void
    {
        // A child a failed cleanup left running, or the zombie's holder, so a regression stops no later than its test.
        foreach (array_filter($this->children, $this->isLive(...)) as $child) {
            posix_kill($child, self::SIGKILL);
        }

        new Filesystem()->remove($this->directory);
    }

    private function pidAfter(string $word, Process $deploy): int
    {
        return (int) $this->matched('/^'.$word.' (\d+)$/m', $deploy)[1];
    }

    private function isGoneWithinSeconds(int $pid, int $seconds): bool
    {
        $until = hrtime(true) + $seconds * 1_000_000_000;

        while ($this->isLive($pid)) {
            if (hrtime(true) >= $until) {
                return false;
            }

            usleep(10_000);
        }

        return true;
    }

    /**
     * @return list<string>
     */
    private function matched(string $pattern, Process $deploy): array
    {
        if (1 !== preg_match($pattern, $deploy->getOutput(), $matches)) {
            self::fail($deploy->getOutput());
        }

        return array_values($matches);
    }

    // The one rule for what alive means in these tests, because the zombie case depends on it: a process that is gone or a zombie is not alive.
    private function isLive(int $pid): bool
    {
        return !in_array($this->stateOf($pid), [null, 'Z', 'X'], true);
    }

    private function stateOf(int $pid): ?string
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        return false !== $stat && 1 === preg_match('/^\d+ \(.*\) (\S) /s', $stat, $fields) ? $fields[1] : null;
    }

    private function php(): string
    {
        $php = new PhpExecutableFinder()->find();
        self::assertNotFalse($php);

        return $php;
    }

    /**
     * @param non-empty-list<string> $command
     * @param array<string, string>  $environment
     * @param list<string>           $ownerArguments
     */
    private function deploy(array $command, array $environment = [], array $ownerArguments = []): Process
    {
        $deploy = $this->onTheInstall([$this->php(), __DIR__.'/Fixtures/deploy-owner.php', '--deploy=+1 hour', '--wait-idle', '--run-deploy', ...$ownerArguments, '--', ...$command], $environment);
        // Taken before any assertion, so tearDown() stops what the stand-ins started even when the supervisor failed.
        preg_match_all('/^(?:child|holder) (\d+)/m', $deploy->getOutput(), $started);
        $this->children = array_map(intval(...), $started[1]);
        self::assertSame(0, $deploy->getExitCode(), $deploy->getOutput().$deploy->getErrorOutput());
        self::assertStringStartsWith("claimed\nidle\n", $deploy->getOutput());

        return $deploy;
    }

    /**
     * @return array{string, int, string}
     */
    private function deployed(Process $deploy): array
    {
        if (1 !== preg_match(self::DEPLOYED, $deploy->getOutput(), $deployed)) {
            self::fail($deploy->getOutput());
        }

        return [$deployed[1], (int) $deployed[2], $deployed[3]];
    }

    /**
     * @param list<string>          $command
     * @param array<string, string> $environment
     */
    private function onTheInstall(array $command, array $environment): Process
    {
        $process = new Process($command, dirname(__DIR__, 5), [...$this->environment(), ...$environment], timeout: self::SECONDS_TO_WAIT);
        $process->run();

        return $process;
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
            'APP_SHARE_DIR' => $this->directory.'/share',
        ];
    }
}
