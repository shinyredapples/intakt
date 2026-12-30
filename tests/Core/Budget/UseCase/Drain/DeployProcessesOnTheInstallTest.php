<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Intakt\Core\Budget\UseCase\Drain\DeployEnd;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DeployMarkerCheck;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessScan;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessStatus;
use Intakt\Core\Budget\UseCase\Drain\DeployProcessTable;
use Intakt\Core\Budget\UseCase\Drain\DeployRun;
use Intakt\Core\Budget\UseCase\Drain\DeploySessionScan;
use Intakt\Core\Budget\UseCase\Drain\DeploySessionStop;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

// The supervisor runs in a separate process of a migrated SQLite install, after the deploy's claim and idle check, as the deploy command will run it; each stand-in reports before it exits, so the test reads what it saw instead of racing it.
#[CoversClass(DeployProcesses::class)]
#[CoversClass(DeployGroupCleanup::class)]
#[CoversClass(DeployProcessStatus::class)]
#[CoversClass(DeployProcessScan::class)]
#[CoversClass(DeployProcessTable::class)]
#[CoversClass(DeployMarkerCheck::class)]
#[CoversClass(DeploySessionScan::class)]
#[CoversClass(DeploySessionStop::class)]
#[CoversClass(DeployRun::class)]
#[CoversClass(DeployEnd::class)]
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

    // The child reports its new group and unchanged session before the leader exits, and records SIGTERM and keeps running, so a cleanup that only waits for it ends not cleaned up and one that never sends it SIGTERM leaves no record.
    public function testAChildThatLeftTheGroupButNotTheSessionGetsSigtermAndIsKilledBeforeTheResult(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-the-group', $this->directory.'/sigterm']);
        $seen = $this->matched('/^child (\d+) group (\d+) session (\d+)$/m', $deploy);
        [$end, $group] = $this->deployed($deploy);

        self::assertNotSame($group, (int) $seen[2], 'The child should have left the group.');
        self::assertSame($group, (int) $seen[3], 'The child should have stayed in the session.');
        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertFalse($this->isLive((int) $seen[1]), 'The child should be gone when the result is returned.');
        self::assertStringEqualsFile($this->directory.'/sigterm', "SIGTERM\n");
    }

    // The cleanup as production builds it, on the machine's whole process table. The end is not asserted, because other processes of the machine that come and go can make it not cleaned up, which is the conservative result.
    public function testTheCleanupOfTheMachinesOwnProcessTableKillsAChildThatLeftTheGroup(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-the-group', $this->directory.'/sigterm'],
            ownerArguments: ['--cleanup-of-the-machine'],
        );
        $child = (int) $this->matched('/^child (\d+) group \d+ session \d+$/m', $deploy)[1];

        self::assertFalse($this->isLive($child), 'The child should be gone when the result is returned.');
        self::assertStringEqualsFile($this->directory.'/sigterm', "SIGTERM\n");
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function outsidersThatMayRun(): iterable
    {
        yield 'a live process' => ['outsider'];
        yield 'state Z with two threads' => ['outsider-zombie-with-two-threads'];
        yield 'state X with two threads' => ['outsider-dead-with-two-threads'];
    }

    // The synthetic process of the session outside the group ends only with SIGKILL, so a cleanup that ignores it, or takes a Z or X whose main thread exited while a second thread runs for gone, ends succeeded without a signal.
    #[DataProvider('outsidersThatMayRun')]
    public function testAProcessOfTheSessionOutsideTheGroupGetsSigtermThenSigkillAfterTheGrace(string $outsiders): void
    {
        $deploy = $this->fakeTable($outsiders, '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('1050', $this->clockMoved($deploy), 'SIGKILL should follow the grace of one second, and the next scan find the process gone.');
    }

    public function testAZombieOfTheSessionOutsideTheGroupCountsAsGoneWithoutASignal(): void
    {
        $deploy = $this->fakeTable('outsider-zombie', '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('0', $this->clockMoved($deploy));
    }

    // Each signal-zero kill to the zombie is refused, as for a process of another user that may have forked after the listing, so a cleanup that takes every zombie outside the group for gone ends succeeded.
    public function testAZombieOfTheSessionOutsideTheGroupTheUserMayNotSignalEndsAsNotCleanedUp(): void
    {
        $deploy = $this->fakeTable('outsider-zombie', '--cleanup-member-refused=4194312');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    // Without its start time the process cannot be told apart from a later one with its pid, so it gets no signal and the cleanup cannot show it gone.
    public function testAProcessOutsideTheGroupWithoutAStartTimeIsNeverSignaledAndEndsAsNotCleanedUp(): void
    {
        $deploy = $this->fakeTable('outsider-without-a-start-time', '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    // The SIGTERM to 4194311 hands pid 4194312 to a process of another session after the scan found 4194312 in the deploy's session, so a cleanup that signals what the scan found without reading the status again reaches the new process.
    public function testAPidTakenByAnotherProcessBeforeItsSigtermGetsNoSignal(): void
    {
        $deploy = $this->fakeTable('outsiders-replaced-at-the-sigterm', '--cleanup-synthetic=4194311,4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194311:15 4194311:9', $this->signalsTo($deploy));
    }

    // The pid changes hands at the SIGKILL to 4194311, because 4194312's grace ends in that same round, so a cleanup that skips the read before SIGKILL reaches the new process.
    public function testAPidTakenByAnotherProcessBeforeItsSigkillGetsNoSigkill(): void
    {
        $deploy = $this->fakeTable('outsiders-replaced-at-the-sigkill', '--cleanup-synthetic=4194311,4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194311:15 4194312:15 4194311:9', $this->signalsTo($deploy));
    }

    // The status line of 4194312 cannot be read right before its first SIGTERM and can again only after 4194311's grace, so a cleanup that starts the grace at a SIGTERM that did not go out sends 4194312 SIGKILL first.
    public function testAProcessWhoseStatusReadFailedBeforeItsSigtermGetsSigtermFirst(): void
    {
        $deploy = $this->fakeTable('outsiders-unreadable-at-the-sigterm', '--cleanup-synthetic=4194311,4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194311:15 4194311:9 4194312:15 4194312:9', $this->signalsTo($deploy));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function pidsTakenWithTheSameStartTime(): iterable
    {
        yield 'before its SIGTERM' => ['outsiders-replaced-with-the-same-start-at-the-sigterm', '4194311:15 4194311:9'];
        yield 'before its SIGKILL' => ['outsiders-replaced-with-the-same-start-at-the-sigkill', '4194311:15 4194312:15 4194311:9'];
    }

    // The process that takes pid 4194312 at the signal to 4194311 has the start tick the scan recorded but another session, so a cleanup that checks only the start time before the signal reaches it.
    #[DataProvider('pidsTakenWithTheSameStartTime')]
    public function testAPidTakenByAProcessOfAnotherSessionWithTheSameStartTimeGetsNoFurtherSignal(string $outsiders, string $signals): void
    {
        $deploy = $this->fakeTable($outsiders, '--cleanup-synthetic=4194311,4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame($signals, $this->signalsTo($deploy));
    }

    // The process appears with the group SIGKILL that comes right before the confirming scan, so a cleanup that only checks that scan for group members ends succeeded at once.
    public function testAProcessTheConfirmingScanFindsOutsideTheGroupIsKilledAfterTheGrace(): void
    {
        $deploy = $this->fakeTable('outsider-at-the-group-kill', '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('1050', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function endsOfAProcessThatForkedAfterTheConfirmingListing(): iterable
    {
        yield 'gone before its read' => ['chain-vanished'];
        yield 'a zombie' => ['chain-zombie'];
        yield 'a zombie back in the group' => ['chain-zombie-in-the-group'];
        yield 'read while it is reaped' => ['chain-being-reaped'];
        yield 'in a session of its own' => ['chain-left-with-setsid'];
    }

    // In the scan the cleanup begins with and in both of the first round a process forks a child after the listing and is no live process of the session at its read, so a cleanup that trusts the confirming scan ends succeeded at once, without a signal to the last child.
    #[DataProvider('endsOfAProcessThatForkedAfterTheConfirmingListing')]
    public function testAChildForkedDuringTheConfirmingScanIsFoundByTheNextRoundAndKilled(string $chain): void
    {
        $deploy = $this->fakeTable($chain, '--cleanup-synthetic=4194310,4194311,4194312,4194313');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194313:15 4194313:9', $this->signalsTo($deploy));
        self::assertSame('1100', $this->clockMoved($deploy), 'The second round should send SIGTERM at 50 ms, and SIGKILL should follow a second later.');
    }

    // A process outside the session cannot fork into it, so its end during the confirming scan costs no further round.
    public function testAProcessOfAnotherSessionThatEndsDuringTheConfirmingScanDoesNotDelayTheEnd(): void
    {
        $deploy = $this->fakeTable('another-session-vanished', '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('0', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function sessionsThatTookTheIdBetweenTwoRounds(): iterable
    {
        yield 'with its leader' => ['session-id-taken'];
        yield 'whose leader has ended' => ['session-id-taken-and-its-leader-gone'];
        yield 'whose listed process ended before its read' => ['session-id-taken-and-its-process-vanished'];
        yield 'whose listed process ended before its read under a pid known from another session' => ['session-id-taken-and-its-process-vanished-with-a-known-pid'];
    }

    // The deploy's last process ends with its SIGKILL and a new session has the same id in the next round, after the group's SIGKILL found no process, so a cleanup that knows the session only by its id signals 4194313, a process the deploy never started.
    #[DataProvider('sessionsThatTookTheIdBetweenTwoRounds')]
    public function testAProcessOfANewSessionThatTookTheSessionIdBetweenTwoRoundsGetsNoSignal(string $session): void
    {
        $deploy = $this->fakeTable($session, '--cleanup-synthetic=4194312,4194313,4194314');

        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function groupsThatTookTheIdBeforeTheFirstRound(): iterable
    {
        yield 'a job of another session' => ['group-id-taken'];
        yield 'a new session whose process is reaped under a pid known from another session' => ['group-id-taken-and-its-process-reaped-with-a-known-pid'];
    }

    // The new group is there before the first round, so a cleanup that looks only for processes of the session, or trusts a pid it knows from another session, finds none and sends the new group its SIGKILL.
    #[DataProvider('groupsThatTookTheIdBeforeTheFirstRound')]
    public function testAGroupOfAnotherSessionThatTookTheGroupIdGetsNoSigkill(string $group): void
    {
        $deploy = $this->fakeTable($group);

        self::assertSame('0', $this->matched('/^group kills (\d+)$/m', $deploy)[1]);
        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function newSessionLeadersElsewhere(): iterable
    {
        yield 'with a new pid' => ['a-new-leader-elsewhere'];
        yield 'with the pid of an earlier leader' => ['a-new-leader-elsewhere-with-a-known-pid'];
    }

    // The new leader may have left the session after it forked, so the round that first reads it at 1050 ms is not trusted; the next one knows it, so a daemon that starts elsewhere cannot keep the cleanup from its end.
    #[DataProvider('newSessionLeadersElsewhere')]
    public function testANewSessionLeaderElsewhereCostsOneRoundOnceTheSessionIsEmpty(string $leader): void
    {
        $deploy = $this->fakeTable($leader, '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('1100', $this->clockMoved($deploy));
    }

    // The group SIGKILL that brings the process moves the clock one second before the confirming scan finds it, so a cleanup that starts its grace at the round's start sends SIGKILL in the next round, at 1100 ms, right after SIGTERM.
    public function testAProcessFoundAfterASlowSignalInTheRoundGetsAFullGraceBeforeSigkill(): void
    {
        $deploy = $this->fakeTable('outsider-at-the-group-kill', '--cleanup-synthetic=4194312', '--cleanup-slow-group-kill');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('2050', $this->clockMoved($deploy), 'SIGTERM should go out at 1000 ms, after the slow kill, and SIGKILL a full second later.');
    }

    // The SIGTERM to the process moves the clock one second before it goes out, so a cleanup that reads the clock before the signal sends SIGKILL in the next round, at 1050 ms, right after SIGTERM.
    public function testAProcessWhoseSigtermIsSlowGetsAFullGraceAfterItBeforeSigkill(): void
    {
        $deploy = $this->fakeTable('outsider', '--cleanup-synthetic=4194312', '--cleanup-slow-sigterm');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('2050', $this->clockMoved($deploy), 'SIGTERM should go out at 1000 ms, after its slow send, and SIGKILL a full second later.');
    }

    // The first SIGTERM to the process is refused, so a cleanup that counts a refused SIGTERM as sent starts the grace there and sends SIGKILL as the only signal.
    public function testAProcessWhoseFirstSigtermWasRefusedGetsSigtermAgainBeforeSigkill(): void
    {
        $deploy = $this->fakeTable('outsider', '--cleanup-synthetic=4194312', '--cleanup-first-sigterm-refused');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('1050', $this->clockMoved($deploy), 'SIGTERM should go out again in the first round, at 0 ms, and SIGKILL a second after it.');
    }

    // The deploy's group is empty, so its first SIGKILL finds no process (ESRCH), while the process outside it keeps the cleanup going for a second of rounds.
    public function testAGroupWhoseSigkillFoundNoProcessGetsNoFurtherSignal(): void
    {
        $deploy = $this->fakeTable('outsider', '--cleanup-synthetic=4194312');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4194312:15 4194312:9', $this->signalsTo($deploy));
        self::assertSame('1', $this->matched('/^group kills (\d+)$/m', $deploy)[1], 'Only the first SIGKILL should go to the group.');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function groupsThatTookTheIdOnceTheGroupWasFoundEmpty(): iterable
    {
        yield 'a new session, before the confirming scan' => ['group-id-reused-at-the-group-kill', ''];
        yield 'a group of another session, before the confirming scan' => ['group-id-reused-elsewhere-at-the-group-kill', ''];
        yield 'a new session, in a later round' => ['group-id-reused-in-a-later-round', '4240:15 4240:9'];
        yield 'a group of another session, in a later round' => ['group-id-reused-elsewhere-in-a-later-round', '4240:15 4240:9'];
        yield 'a new session of a marked process\'s child' => ['group-id-reused-by-a-marked-child', '4240:15 4240:9'];
    }

    // The group's SIGKILL finds no process (ESRCH) before a new group takes its id, so a cleanup that signals the group again reaches the new one, and one that takes every later process with the id for a stranger ends succeeded, also while a child of a marked process runs.
    #[DataProvider('groupsThatTookTheIdOnceTheGroupWasFoundEmpty')]
    public function testAGroupThatReusesTheIdOfTheEmptyGroupGetsNoSignalAndEndsAsNotCleanedUp(string $group, string $signals): void
    {
        $deploy = $this->fakeTable($group, '--cleanup-synthetic=4240,4242');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame($signals, $this->signalsTo($deploy));
        self::assertSame('1', $this->matched('/^group kills (\d+)$/m', $deploy)[1], 'Only the SIGKILL that found the group empty should go to its id.');
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    public function testAMarkedProcessThatReusesTheIdInAnotherSessionIsStoppedByItsMarkerAndEndsAsSucceeded(): void
    {
        $deploy = $this->fakeTable('group-id-reused-elsewhere-by-a-marked-child', '--cleanup-synthetic=4240');

        [$end, $group] = $this->deployed($deploy);
        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertSame(sprintf('4240:15 4240:9 %1$d:15 %1$d:9', $group), $this->signalsTo($deploy));
        self::assertSame('1', $this->matched('/^group kills (\d+)$/m', $deploy)[1], 'The marked process should be signaled by its pid, not by its group.');
    }

    // The process takes every signal and stays until the mock clock reaches the deadline, so the first scan that finds it gone comes after it.
    public function testAProcessOutsideTheGroupFirstGoneAtTheDeadlineEndsAsNotCleanedUp(): void
    {
        $deploy = $this->fakeTable('outsider', '--cleanup-member-signalable=4194312', '--cleanup-gone-at-the-deadline');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertStringStartsWith('4194312:15 4194312:9 4194312:9', $this->signalsTo($deploy));
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    // The child reports its new session before the leader exits, and records SIGTERM and keeps running, so a cleanup that looks only at the group and the session ends succeeded while it runs.
    public function testAMarkedChildInASessionOfItsOwnGetsSigtermAndIsKilledBeforeTheResult(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-the-session', $this->directory.'/sigterm']);
        $seen = $this->matched('/^child (\d+) group (\d+) session (\d+)$/m', $deploy);
        [$end, $group] = $this->deployed($deploy);

        self::assertNotSame($group, (int) $seen[3], 'The child should have left the session.');
        self::assertSame($seen[1], $seen[3], 'The child should lead a session of its own.');
        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertFalse($this->isLive((int) $seen[1]), 'The child should be gone when the result is returned.');
        self::assertStringEqualsFile($this->directory.'/sigterm', "SIGTERM\n");
    }

    // The cleanup as production builds it, so the end is not asserted, as for the child that left the group above.
    public function testTheCleanupOfTheMachinesOwnProcessTableKillsAMarkedChildInASessionOfItsOwn(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-the-session', $this->directory.'/sigterm'],
            ownerArguments: ['--cleanup-of-the-machine'],
        );
        $child = (int) $this->matched('/^child (\d+) group \d+ session \d+$/m', $deploy)[1];

        self::assertFalse($this->isLive($child), 'The child should be gone when the result is returned.');
        self::assertStringEqualsFile($this->directory.'/sigterm', "SIGTERM\n");
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function listingsTheLeaderOutruns(): iterable
    {
        yield 'the scan the cleanup begins with' => [1];
        yield 'the scan of the first round' => [2];
    }

    // The process table captures a listing with the leader in it, then has the leader fork and exit before the listing is returned, so that scan sees neither of them; a cleanup that ends at an empty scan ends succeeded while the child runs.
    #[DataProvider('listingsTheLeaderOutruns')]
    public function testAMarkedLeaderThatStartsASessionForksAndExitsDuringAScanLeavesNoChildBehind(int $listing): void
    {
        new Filesystem()->dumpFile($this->directory.'/race/listing', (string) $listing);
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-racing-leader', $this->directory.'/race'],
            ownerArguments: ['--cleanup-race='.$this->directory.'/race'],
        );
        $child = (int) file_get_contents($this->directory.'/race/child');
        $this->children[] = $child;

        self::assertGreaterThan(1, $child, 'The leader should have forked during the scan.');
        self::assertFalse($this->isLive((int) file_get_contents($this->directory.'/race/leader')));
        self::assertFalse($this->isLive($child), 'The child should be gone when the result is returned.');
        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function markedProcessesOfAnotherSession(): iterable
    {
        yield 'there from the start' => ['detached'];
        yield 'first found by the confirming scan' => ['detached-at-the-group-kill'];
    }

    #[DataProvider('markedProcessesOfAnotherSession')]
    public function testAMarkedProcessOfAnotherSessionGetsSigtermThenSigkillAfterTheGrace(string $detached): void
    {
        $deploy = $this->fakeTable($detached, '--cleanup-synthetic=4242');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4242:15 4242:9', $this->signalsTo($deploy));
        self::assertSame('1050', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function processesOfAnotherSessionThatAreNotTheDeploys(): iterable
    {
        yield 'the marker of another run' => ['detached-of-another-run'];
        yield 'a value that only begins with the marker' => ['detached-with-a-longer-value'];
        yield 'a variable whose name only ends like the marker' => ['detached-with-a-longer-name'];
        yield 'a kernel thread, whose environment the user may not read' => ['detached-of-the-kernel'];
        yield 'a zombie, which runs nothing' => ['detached-zombie'];
    }

    #[DataProvider('processesOfAnotherSessionThatAreNotTheDeploys')]
    public function testAProcessOfAnotherSessionThatIsNotTheDeploysGetsNoSignalAndCostsNoTime(string $process): void
    {
        $deploy = $this->fakeTable($process, '--cleanup-synthetic=4242');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('0', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function processesThatMayBeTheDeploys(): iterable
    {
        yield 'an unreadable environment' => ['detached-without-a-readable-environment'];
        yield 'an empty environment, as in the middle of an exec' => ['detached-with-an-empty-environment'];
        yield 'the marker and an unreadable status line' => ['detached-without-a-readable-status'];
        yield 'the marker and no start time' => ['detached-without-a-start-time'];
    }

    // The process may be a marked one that still runs, so a cleanup that takes what it cannot read for nothing ends succeeded, and one that signals it may reach a process the deploy never started.
    #[DataProvider('processesThatMayBeTheDeploys')]
    public function testAProcessThatMayBeAMarkedOneGetsNoSignalAndEndsAsNotCleanedUp(string $process): void
    {
        $deploy = $this->fakeTable($process, '--cleanup-synthetic=4242');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string, DeployEnd}>
     */
    public static function startTimesBeforeTheLaunch(): iterable
    {
        yield 'the same process' => ['300', DeployEnd::Succeeded];
        yield 'an earlier process with its pid' => ['299', DeployEnd::NotCleanedUp];
    }

    // The environment of 4242 cannot be read, so only the listing made before the launch can show that the deploy did not start it, and only for the process that ran then.
    #[DataProvider('startTimesBeforeTheLaunch')]
    public function testAnUnreadableProcessIsNotTheDeploysOnlyIfItRanBeforeTheLaunch(string $start, DeployEnd $end): void
    {
        $deploy = $this->fakeTable('unreadable-since-before-the-launch', '--cleanup-synthetic=4242', '--cleanup-running-before-the-launch='.$start);

        self::assertSame($end->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unreadableProcessesOfASessionFromBeforeTheLaunch(): iterable
    {
        yield 'an unreadable environment' => ['unreadable-in-an-older-session'];
        yield 'an empty environment' => ['empty-in-an-older-session'];
        yield 'the older member has ended and is not reaped yet' => ['unreadable-in-an-older-session-of-a-zombie'];
    }

    // No process can join a session, so one with a member from before the launch holds nothing the deploy started.
    #[DataProvider('unreadableProcessesOfASessionFromBeforeTheLaunch')]
    public function testAnUnreadableProcessOfASessionFromBeforeTheLaunchGetsNoSignalAndCostsNoTime(string $process): void
    {
        $deploy = $this->fakeTable($process, '--cleanup-synthetic=4243', '--cleanup-running-before-the-launch=300');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('0', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function unreadableProcessesNoOlderSessionClears(): iterable
    {
        yield 'another process took the pid of the older member' => ['unreadable-in-an-older-session', '299'];
        yield 'the older member left the session' => ['unreadable-in-a-session-its-older-member-left', '300'];
        yield 'a session of its own, while an older one lives on' => ['unreadable-in-a-new-session', '300'];
    }

    #[DataProvider('unreadableProcessesNoOlderSessionClears')]
    public function testAnUnreadableProcessWithoutAProvenOlderSessionEndsAsNotCleanedUp(string $process, string $start): void
    {
        $deploy = $this->fakeTable($process, '--cleanup-synthetic=4243', '--cleanup-running-before-the-launch='.$start);

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    // A process of an older session can get the marker from someone who hands it on, so a readable environment still decides.
    public function testAMarkedProcessOfASessionFromBeforeTheLaunchIsStillStopped(): void
    {
        $deploy = $this->fakeTable('marked-in-an-older-session', '--cleanup-synthetic=4243', '--cleanup-running-before-the-launch=300');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4243:15 4243:9', $this->signalsTo($deploy));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function detachedPidsTakenBeforeASignal(): iterable
    {
        yield 'before its SIGTERM' => ['detached-replaced-at-the-sigterm', '4241:15 4241:9'];
        yield 'before its SIGKILL' => ['detached-replaced-at-the-sigkill', '4241:15 4242:15 4241:9'];
    }

    // The signal to 4241 hands pid 4242 to a process without the marker after the scan found 4242 marked, so a cleanup that does not read the status again right before the signal reaches the new process.
    #[DataProvider('detachedPidsTakenBeforeASignal')]
    public function testAPidOfAMarkedProcessTakenByAnotherGetsNoFurtherSignal(string $detached, string $signals): void
    {
        $deploy = $this->fakeTable($detached, '--cleanup-synthetic=4241,4242');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame($signals, $this->signalsTo($deploy));
    }

    // Another session's group has the deploy's id, so the group and the session get no signal, but the marker still names the process outside them.
    public function testAMarkedProcessIsStoppedAlsoOnceAnotherGroupHasTheDeploysId(): void
    {
        $deploy = $this->fakeTable('detached-while-the-group-id-is-taken', '--cleanup-synthetic=4242,4243');

        self::assertSame('4242:15 4242:9', $this->signalsTo($deploy));
        self::assertSame('0', $this->matched('/^group kills (\d+)$/m', $deploy)[1]);
        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function detachedParentsTheConfirmingScanDoesNotSeeRunning(): iterable
    {
        yield 'gone before its read' => ['late-child-of-a-vanished'];
        yield 'a zombie' => ['late-child-of-a-zombie'];
        yield 'without the marker after an exec' => ['late-child-of-one-that-dropped-the-marker'];
    }

    // The parent is first listed by the confirming scan and forks a marked child right after that listing, so a cleanup that trusts the scan, because it shows no marked process, ends succeeded at once while the child runs.
    #[DataProvider('detachedParentsTheConfirmingScanDoesNotSeeRunning')]
    public function testAMarkedChildForkedDuringTheConfirmingScanIsFoundByTheNextRoundAndKilled(string $parent): void
    {
        $deploy = $this->fakeTable($parent, '--cleanup-synthetic=4240,4242,4243');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4243:15 4243:9', $this->signalsTo($deploy));
        self::assertSame('1100', $this->clockMoved($deploy), 'The second round should send SIGTERM at 50 ms, and SIGKILL should follow a second later.');
    }

    // Nothing names the run of a pid gone before its status read, so even one that started nothing costs the round whose confirming scan lists it first.
    public function testAnUnrelatedPidGoneBeforeItsStatusReadInTheConfirmingScanCostsOneRound(): void
    {
        $deploy = $this->fakeTable('unrelated-gone-in-the-confirming-listing', '--cleanup-synthetic=4240,4242');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('50', $this->clockMoved($deploy), 'The second round should confirm the end after one pause.');
    }

    // The parent forks right after the listing that names it and is gone at its read, and its child cannot be told to be the deploy's or a stranger.
    public function testAnUnreadableChildOfAPidGoneBeforeItsStatusReadEndsAsNotCleanedUp(): void
    {
        $deploy = $this->fakeTable('unreadable-late-child-of-a-vanished', '--cleanup-synthetic=4240,4242,4243');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function sessionsUnderProcessChurn(): iterable
    {
        yield 'empty, so no round is trusted with a group SIGKILL' => ['none', '0'];
        yield 'holding a zombie, so no confirming scan is trusted' => ['outsider-zombie', '1'];
    }

    // Each listing names another pid that is gone before its status read, so only the deadline ends the rounds, although each table without them ends succeeded.
    #[DataProvider('sessionsUnderProcessChurn')]
    public function testNewPidsGoneBeforeTheirStatusReadInEveryScanEndAsNotCleanedUp(string $members, string $groupKills): void
    {
        $deploy = $this->fakeTable($members, '--cleanup-synthetic=4194312', '--cleanup-churning');

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertSame('', $this->signalsTo($deploy));
        self::assertSame($groupKills, $this->matched('/^group kills (\d+)$/m', $deploy)[1]);
        self::assertSame('10000', $this->clockMoved($deploy));
    }

    // The parent holds the member unreaped in a session of its own, without the marker, until the test kills it after the result, and the leader exits only after it has seen the state Z, so a check by signal zero finds the member and fails.
    public function testAGroupWhoseOnlyMemberIsAZombieCountsAsGone(): void
    {
        $deploy = $this->deploy([$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'leave-a-zombie']);

        $seen = $this->matched('/^holder (\d+) zombie (\d+)$/m', $deploy);

        $holder = (int) $seen[1];
        $zombie = (int) $seen[2];
        [$end, $group] = $this->deployed($deploy);

        self::assertSame(DeployEnd::Succeeded->value, $end);
        self::assertSame('Z', $this->stateOf($zombie), 'The member should still be a zombie when the result is returned.');
        self::assertNotSame($group, posix_getsid($holder), 'The parent should be outside the session.');
        self::assertTrue($this->isLive($holder));
        self::assertFalse($this->isLive($zombie));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function membersTheCleanupCannotShowToBeGone(): iterable
    {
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
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-refused=4194312'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function membersWhoseMainThreadExitedWhileAnotherRuns(): iterable
    {
        yield 'state Z with two threads' => ['zombie-with-two-threads'];
        yield 'state X with two threads' => ['dead-with-two-threads'];
    }

    // The member may be signaled and the group SIGKILL is delivered, because that forces the order in which a cleanup that trusts every Z or X ends succeeded at once, while a process whose main thread exited with pthread_exit still runs its other threads.
    #[DataProvider('membersWhoseMainThreadExitedWhileAnotherRuns')]
    public function testAMemberInStateZOrXWithASecondThreadKeepsTheGroupPresentUntilNotCleanedUp(string $members): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', $members],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-signalable=4194312'],
        );

        self::assertSame(DeployEnd::NotCleanedUp->value, $this->deployed($deploy)[0]);
        self::assertGreaterThanOrEqual(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    // The same table and signals as the test above with one thread, so the two-thread member is told apart by its thread count and not by a status line the cleanup cannot parse.
    public function testAMemberInStateZWithOneThreadThatMayBeSignaledCountsAsGone(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'zombie'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-signalable=4194312'],
        );

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertLessThan(10, (int) $this->matched('/^cleanup clock moved (\d+) seconds$/m', $deploy)[1]);
    }

    // The listed member has no folder to read while a signal-zero kill to it is refused, which forces the order of a live process whose metadata cannot be read next to a group kill that skipped it; a cleanup that takes a missing folder for a gone process ends succeeded.
    public function testAListedMemberWithoutAReadableFolderIsNotTrustedAndEndsAsNotCleanedUp(): void
    {
        $deploy = $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', 'listed-without-folder'],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', '--cleanup-member-refused=4194312'],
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

    // The detached process is missing from every other listing, and the older one stands for any process of the machine whose environment the deploy's user may not read. The listing before the launch has to show the older one, because nothing else tells it from a process of the deploy, and one that leaves it out ends the deploy as not cleaned up.
    public function testADetachedProcessThatComesAndGoesInTheListingsIsStoppedBesideAnUnreadableOneFromBeforeTheLaunch(): void
    {
        $deploy = $this->fakeTable('detached-beside-an-unreadable-older-one', '--cleanup-synthetic=4242,4243', '--cleanup-running-before-the-launch=300', '--cleanup-alternating');

        self::assertSame(DeployEnd::Succeeded->value, $this->deployed($deploy)[0]);
        self::assertSame('4243:15 4243:9', $this->signalsTo($deploy), 'Only the marked process should get a signal.');
        self::assertSame('1050', $this->clockMoved($deploy), 'The confirming scan at 1000 ms should send SIGKILL, and the next round find the process gone.');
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

    private function fakeTable(string $members, string ...$ownerArguments): Process
    {
        return $this->deploy(
            [$this->php(), __DIR__.'/Fixtures/deploy-command.php', 'fake-members', $this->directory.'/proc', $members],
            ownerArguments: ['--cleanup-proc='.$this->directory.'/proc', ...array_values($ownerArguments)],
        );
    }

    private function signalsTo(Process $deploy): string
    {
        return $this->matched('/^signals to synthetic processes \[(.*)\]$/m', $deploy)[1];
    }

    private function clockMoved(Process $deploy): string
    {
        return $this->matched('/^cleanup clock moved milliseconds (\d+)$/m', $deploy)[1];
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

    // The one rule for what alive means in these tests, because the zombie case depends on it: a process that is gone, or in state Z or X with no thread left but its last (num_threads, field 20 of proc_pid_stat(5)), is not alive.
    private function isLive(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');

        if (false === $stat || 1 !== preg_match('/^\d+ \(.*\) (\S) (?:-?\d+ ){16}(\d+)\s/s', $stat, $fields)) {
            return false;
        }

        return !in_array($fields[1], ['Z', 'X'], true) || '1' !== $fields[2];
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
