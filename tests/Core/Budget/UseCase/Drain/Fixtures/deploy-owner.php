<?php

declare(strict_types=1);

use Doctrine\DBAL\Connection;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployReviewAdmissionMark;
use Intakt\Core\Budget\UseCase\Drain\DeployGroupCleanup;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Build\UseCase\BuildTask\ClaimRunLock;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Domain\LaneTaskState;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\SlotCurrentBuildClaims;
use Intakt\Core\Watcher\Domain\NoFreeReviewSlot;
use Intakt\Core\Watcher\Infrastructure\ReviewSlots;
use Intakt\Kernel;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\AlternatingProcessTable;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ChurningProcessTable;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\InstallProcessTable;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ProcessStatLine;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\RacingLeaderProcessTable;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ReportingClock;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Uid\Uuid;

// A process of the install for DeployDrainTest and DeployProcessesOnTheInstallTest, in one of five roles: an owner that holds the container's own DeployOwnership (so the test proves the directory the install shares) until it is killed or told to end; a deploy (--deploy=<end>) that claims it, places its drain until <end> and, with --wait-idle, waits until no held build claim runs and closes review admission (with --pause-in-the-idle-read, it stops inside that read until the test's word), and with --run-deploy runs the command after "--" as the deploy's command, so the supervision is proved in a process of a migrated install; a lift (--lift) that holds it, waits for the test's word, then lifts the drain as intakt:undrain does; a build (--hold-a-build=parked|running) that claims build slot 2 for task 7 and, when running, holds that claim's run marker until the test's word; or a round (--start-a-round) that asks the container's review slots to start one review round.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$options = getopt('', ['with-child', 'until-told', 'deploy:', 'lift', 'hold-clock', 'wait-idle', 'hold-a-build:', 'pause-in-the-idle-read', 'start-a-round', 'run-deploy', 'cleanup-proc:', 'cleanup-alternating', 'cleanup-churning', 'cleanup-kill-refused', 'cleanup-member-refused:', 'cleanup-member-signalable:', 'cleanup-gone-at-the-deadline', 'cleanup-synthetic:', 'cleanup-slow-group-kill', 'cleanup-slow-sigterm', 'cleanup-first-sigterm-refused', 'cleanup-of-the-machine', 'cleanup-running-before-the-launch:', 'cleanup-race:'], $rest);
assert(false !== $options);
$arguments = $_SERVER['argv'] ?? [];
assert(is_array($arguments));
$command = array_values(array_filter(array_slice($arguments, $rest), is_string(...)));

// Told to end through a line on stdin, so the test decides when the claim is given back.
$holdTheClaim = static function () use ($options): void {
    if (array_key_exists('until-told', $options)) {
        fgets(STDIN);

        return;
    }

    sleep(600);
};

if (array_key_exists('lift', $options)) {
    $services->get(DeployOwnership::class)->whileOwned(static function () use ($services): void {
        echo "lifting\n";
        fgets(STDIN);
        echo $services->get(DeployReviewAdmissionMark::class)->liftTheDrain() ? "lifted\n" : "nothing lifted\n";
    });

    exit(0);
}

// Through the container's review slots, so the round start reads the mark exactly as the watcher does.
if (array_key_exists('start-a-round', $options)) {
    try {
        $services->get(ReviewSlots::class)->startInAFreeSlot(static function (): void {
            echo "round started\n";
        });
    } catch (NoFreeReviewSlot $held) {
        echo 'round held back: ', $held->getMessage(), "\n";
    }

    exit(0);
}

if (array_key_exists('hold-a-build', $options)) {
    $connection = $services->get(Connection::class);
    $claim = new SlotClaim('demo', 7, 2, new NativeClock('UTC')->now());
    $connection->insert('lane_task', ['id' => Uuid::v7(), 'project' => $claim->project, 'task' => $claim->task, 'state' => LaneTaskState::Waiting->value], ['id' => UuidType::NAME]);
    $slots = new BuildSlots($connection);
    $slots->open($claim->slot);
    if (!$slots->claim(Branch::of($claim->project, $claim->task, null), $claim)) {
        echo "slot busy\n";

        exit(1);
    }

    echo 'held slot ', $claim->slot, ' for task ', $claim->task, "\n";

    if ('running' === $options['hold-a-build']) {
        // The marker the build handler holds, so the deploy probes exactly what a running build holds.
        new ClaimRunLock($services->get(LockFactory::class))->whileRunning($claim, static function (): void {
            echo "running\n";
            fgets(STDIN);
        });
        echo "stopped\n";
    }

    exit(0);
}

if (array_key_exists('deploy', $options)) {
    assert(is_string($options['deploy']));
    $end = new NativeClock('UTC')->now()->modify($options['deploy']);

    // The installed service claims unless the order is forced: then only its clock is replaced, on the lock directory the install configures.
    $ownership = array_key_exists('hold-clock', $options)
        ? new DeployOwnership($kernel->getContainer()->getParameter('kernel.share_dir').'/deploy', new ReportingClock(true))
        : $services->get(DeployOwnership::class);

    $claims = new SlotCurrentBuildClaims($services->get(Connection::class));

    // Stops inside the final idle read until the test's word, so the test can ask for a round while the deploy holds the round-start lock.
    if (array_key_exists('pause-in-the-idle-read', $options)) {
        $claims = new readonly class($claims) implements CurrentBuildClaims {
            public function __construct(private CurrentBuildClaims $claims)
            {
            }

            public function held(): array
            {
                $held = $this->claims->held();
                echo "reading idle\n";
                fgets(STDIN);

                return $held;
            }
        };
    }

    // Built on the install's connection, lock store and deploy folder, with a clock that reports the first sleep, so the test sees the deploy wait for a running build and the container's review slots read the mark it writes.
    $idle = new DeployIdle(
        $claims,
        new ClaimRunLock($services->get(LockFactory::class)),
        $services->get(LockFactory::class),
        $services->get(DeployReviewAdmissionMark::class),
        new ReportingClock(false),
    );

    try {
        $ownership->claim(static function () use ($services, $end, $holdTheClaim, $options, $idle, $command): void {
            $drain = $services->get(DeployReviewAdmissionMark::class)->placeTheDeploysDrain($end);
            echo "claimed\n";

            if (array_key_exists('wait-idle', $options)) {
                echo $idle->closeReviewAdmissionOnceIdle(600, $drain, static fn (): bool => false)->value, "\n";
            }

            if (array_key_exists('run-deploy', $options)) {
                assert([] !== $command);
                // The cleanup's options force orders a real race cannot time, on a clock that moves only when the cleanup or a slow signal sleeps, because a deadline then passes at once and the test reads how far the clock moved. A synthetic pid gets no real signal, because no process of the machine has it and the kernel would answer each one with ESRCH.
                $mock = new MockClock();
                $table = is_string($options['cleanup-proc'] ?? null) ? $options['cleanup-proc'] : '/proc';
                $clock = array_key_exists('cleanup-gone-at-the-deadline', $options) ? new readonly class($mock, $table) implements ClockInterface {
                    private DateTimeImmutable $started;

                    public function __construct(private MockClock $clock, private string $table)
                    {
                        $this->started = $clock->now();
                    }

                    public function now(): DateTimeImmutable
                    {
                        return $this->clock->now();
                    }

                    public function sleep(float|int $seconds): void
                    {
                        $this->clock->sleep($seconds);
                        if ($this->clock->now() >= $this->started->modify('+10 seconds')) {
                            new Filesystem()->remove($this->table.'/4194312');
                        }
                    }

                    public function withTimeZone(DateTimeZone|string $timezone): static
                    {
                        return $this;
                    }
                } : $mock;
                $kills = [];
                $refused = array_key_exists('cleanup-kill-refused', $options);
                $refusedMember = is_string($options['cleanup-member-refused'] ?? null) ? (int) $options['cleanup-member-refused'] : null;
                $signalableMember = is_string($options['cleanup-member-signalable'] ?? null) ? (int) $options['cleanup-member-signalable'] : null;
                $synthetic = is_string($options['cleanup-synthetic'] ?? null) ? array_map(intval(...), explode(',', $options['cleanup-synthetic'])) : [];
                $sent = [];
                $slowGroupKill = array_key_exists('cleanup-slow-group-kill', $options);
                $slowSigterm = array_key_exists('cleanup-slow-sigterm', $options);
                $firstSigtermRefused = array_key_exists('cleanup-first-sigterm-refused', $options);
                $refusedOnce = [];
                $leader = null;
                $signal = static function (int $target, int $signal) use ($clock, &$kills, &$sent, &$refusedOnce, &$leader, $refused, $refusedMember, $signalableMember, $synthetic, $table, $slowGroupKill, $slowSigterm, $firstSigtermRefused): int {
                    // The deploy's leader is reaped before the cleanup, so a fake process under its pid is synthetic too. No test knows that pid in advance, so it is learned from the group's signal, which goes out before a change brings such a process.
                    if ($target < 0) {
                        $leader = -$target;
                    }

                    if ($slowGroupKill && $target < 0 && 9 === $signal) {
                        $clock->sleep(1);
                    }

                    // A change the stand-in prepared for this signal to this target enters the table before the signal goes out, because that forces the point of the cleanup at which it happens.
                    $change = $table.'/.on-'.($target < 0 ? 'group' : $target).'-'.$signal;
                    if (is_dir($change)) {
                        // Moved aside first, because a change can hold the next one for the same signal to the same target.
                        $taken = $table.'/.taken';
                        new Filesystem()->rename($change, $taken);
                        foreach (array_diff((array) scandir($taken), ['.', '..']) as $entry) {
                            new Filesystem()->remove($table.'/'.$entry);
                            new Filesystem()->rename($taken.'/'.$entry, $table.'/'.$entry);
                        }

                        new Filesystem()->remove($taken);
                    }

                    // No real process has a synthetic pid, so its signal is only recorded, and SIGKILL removes its entry as the kill would end it.
                    if ($target === $leader || in_array($target, $synthetic, true)) {
                        if ($slowSigterm && 15 === $signal) {
                            $clock->sleep(1);
                        }

                        if ($firstSigtermRefused && 15 === $signal && !in_array($target, $refusedOnce, true)) {
                            $refusedOnce[] = $target;

                            return 1;
                        }

                        if (0 !== $signal) {
                            $sent[] = $target.':'.$signal;
                        }

                        // An entry without a folder is a process that ended after the listing, so no signal finds it (ESRCH) and the next listing lacks it.
                        $isGone = !is_dir($table.'/'.$target);
                        if (9 === $signal || $isGone) {
                            new Filesystem()->remove($table.'/'.$target);
                        }

                        return $isGone ? 3 : 0;
                    }

                    if ($target === $signalableMember && 0 !== $signal) {
                        $sent[] = $target.':'.$signal;
                    }

                    if ($target === $refusedMember) {
                        return 1;
                    }

                    if ($target === $signalableMember) {
                        return 0;
                    }

                    if (9 === $signal && null !== $refusedMember) {
                        return 0;
                    }

                    if (9 !== $signal) {
                        return posix_kill($target, $signal) ? 0 : posix_get_last_error();
                    }

                    $kills[] = $clock->now()->format('U.u');
                    // A cleanup that never pauses would spin until the test's wait, so it ends here with its count instead.
                    if (array_count_values($kills)[end($kills)] > 100) {
                        echo "group kills without a pause\n";

                        exit(1);
                    }

                    return $refused ? 1 : (posix_kill($target, $signal) ? 0 : posix_get_last_error());
                };
                // A process of another session whose environment cannot be read, in the table before the launch, so only its start time there tells it from one the deploy started. Written before a wrapper takes the table's place, because the wrappers only read.
                if (is_string($options['cleanup-running-before-the-launch'] ?? null)) {
                    new Filesystem()->dumpFile($table.'/4242/stat', new ProcessStatLine(4242, 'a b', 'S', 4194305, 4194305, 1, (int) $options['cleanup-running-before-the-launch'])->line());
                }

                if (array_key_exists('cleanup-alternating', $options)) {
                    // There before the launch, because the wrapper takes its first listing for the one before the launch and a missing folder gives none.
                    new Filesystem()->mkdir($table);
                    stream_wrapper_register(AlternatingProcessTable::SCHEME, AlternatingProcessTable::class);
                    $table = AlternatingProcessTable::SCHEME.'://'.$table;
                }
                if (array_key_exists('cleanup-churning', $options)) {
                    stream_wrapper_register(ChurningProcessTable::SCHEME, ChurningProcessTable::class);
                    $table = ChurningProcessTable::SCHEME.'://'.$table;
                }

                stream_wrapper_register(InstallProcessTable::SCHEME, InstallProcessTable::class);
                stream_wrapper_register(RacingLeaderProcessTable::SCHEME, RacingLeaderProcessTable::class);
                // Told through the environment, because PHP builds the table's wrapper itself for every listing.
                if (is_string($options['cleanup-race'] ?? null)) {
                    putenv(RacingLeaderProcessTable::RACE.'='.$options['cleanup-race']);
                }
                $cleanup = match (true) {
                    array_key_exists('cleanup-proc', $options) => new DeployGroupCleanup($clock, $table, $signal),
                    array_key_exists('cleanup-of-the-machine', $options) => new DeployGroupCleanup(),
                    array_key_exists('cleanup-race', $options) => new DeployGroupCleanup(processTable: RacingLeaderProcessTable::SCHEME.'://'.InstallProcessTable::SCHEME.':///proc'),
                    // The real processes and signals, but without the machine's other processes, because one that comes or goes in every scan would decide the end.
                    default => new DeployGroupCleanup(processTable: InstallProcessTable::SCHEME.':///proc'),
                };
                $started = $clock->now();
                $run = new DeployProcesses($cleanup)->run($command, static function (string $type, string $data): void {
                    echo $data;
                });
                echo 'cleanup clock moved ', $clock->now()->getTimestamp() - $started->getTimestamp(), " seconds\n";
                echo 'most group kills at one clock time ', max([0, ...array_count_values($kills)]), "\n";
                // In milliseconds too, because the mock clock starts within a second and whole seconds of a short cleanup can round either way.
                echo 'cleanup clock moved milliseconds ', (int) round(((float) $clock->now()->format('U.u') - (float) $started->format('U.u')) * 1000), "\n";
                echo 'group kills ', count($kills), "\n";
                echo 'signals to synthetic processes [', implode(' ', $sent), "]\n";
                echo 'deployed ', $run->end->value, ' group ', $run->group, ' marker ', $run->marker, "\n";

                return;
            }

            $holdTheClaim();
        });
    } catch (DeployInProgress|DeployLockUnreadable $refused) {
        echo 'refused: ', $refused->getMessage(), "\n";

        exit(1);
    }
    // Boundary: the deploy's idle wait, reported as one line, so the test reads why it ended.
    catch (Throwable $failed) {
        echo 'failed: ', $failed->getMessage(), "\n";

        exit(1);
    }

    exit(0);
}

$services->get(DeployOwnership::class)->whileOwned(static function () use ($options, $holdTheClaim): void {
    echo "claimed\n";

    // A child that outlives this owner, as a deploy's command does once its owner is killed; it reports only after its exec, so a lock it could inherit would already be held.
    if (array_key_exists('with-child', $options)) {
        $child = proc_open(
            [PHP_BINARY, '-r', 'echo getmypid(), "\n"; sleep(600);'],
            [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
            $pipes,
        );
        assert(false !== $child);
        echo 'child ', trim((string) fgets($pipes[1])), "\n";
    }

    $holdTheClaim();
});
