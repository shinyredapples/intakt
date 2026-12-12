<?php

declare(strict_types=1);

use Intakt\Core\Budget\Contract\RoundAdmission;
use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Contract\StartRefused;
use Intakt\Core\Budget\Domain\OwnerHoldEnd;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\DeployRoundGate;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Budget\UseCase\Drain\DeployIdle;
use Intakt\Core\Budget\UseCase\Drain\DeployProcesses;
use Intakt\Core\Budget\UseCase\Drain\DeployStop;
use Intakt\Core\Budget\UseCase\Drain\DrainCommand;
use Intakt\Core\Budget\UseCase\Drain\DrainedDeploy;
use Intakt\Core\Budget\UseCase\Drain\MarkedProcesses;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\BuildClaimedTaskHandler;
use Intakt\Core\Lanes\Contract\CurrentBuildClaims;
use Intakt\Core\Lanes\Contract\SlotClaim;
use Intakt\Core\Lanes\Domain\Branch;
use Intakt\Core\Lanes\Infrastructure\BuildSlots;
use Intakt\Core\Lanes\Infrastructure\LaneTasks;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Kernel;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\ReportingClock;
use Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures\SteppingClock;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Input\ArgvInput;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

// A process of the install for DeployDrainTest, in one of three roles: an owner that holds the container's own DeployOwnership (so the test proves the directory the install shares) until it is killed or told to end; a deploy (--deploy=<end>) that claims it and places its drain until <end>; or a lift (--lift) that holds it, waits for the test's word, then lifts the drain as intakt:undrain does. Four more roles write or run the work a drained deploy waits for (or must not wait for), and one runs a drained deploy whose command is supervised on a stepping clock.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$options = getopt('', ['with-child', 'until-told', 'deploy:', 'lift', 'hold-clock', 'hold-a-build', 'run-the-builds', 'start-a-round', 'judge-the-round', 'drain-and-deploy', 'jump-when:', 'table:'], $rest);
assert(false !== $options);

// On a SteppingClock, because a deploy reaches its deadline only after two hours and a process SIGKILL cannot end does not exist on a real process table: runs intakt:drain --wait -- <the words after this script's own -->, where --jump-when=<file> moves its time three hours on once the command has made that file, past the deploy's deadline; --table=<folder> reads the deploy's processes from a stand-in process table.
if (array_key_exists('drain-and-deploy', $options)) {
    $jumped = false;
    $jumpWhen = $options['jump-when'] ?? null;
    $table = $options['table'] ?? MarkedProcesses::TABLE;
    assert((null === $jumpWhen || is_string($jumpWhen)) && is_string($table));
    $clock = new SteppingClock(static function (MockClock $time) use (&$jumped, $jumpWhen): void {
        if (!$jumped && null !== $jumpWhen && is_file($jumpWhen)) {
            $jumped = true;
            $time->modify('+3 hours');
        }
    });
    $deploy = new DrainedDeploy($services->get(DeployOwnership::class), $services->get(OwnerHolds::class), $services->get(OwnerHoldEnd::class), $services->get(DeployIdle::class), new DeployProcesses($clock, $services->get(DeployStop::class), table: $table), $services->get(DeployRoundGate::class), new NativeClock('UTC'));
    $application = new Application();
    $application->setAutoExit(false);
    $application->addCommand(new DrainCommand($services->get(OwnerHolds::class), $services->get(OwnerHoldEnd::class), $deploy, $services->get(DeployStop::class), $services->get(DeployOwnership::class)));

    $words = array_values(array_filter(array_slice((array) $_SERVER['argv'], $rest), is_string(...)));

    exit($application->run(new ArgvInput(['deploy-owner.php', 'intakt:drain', '--wait', '--', ...$words])));
}

// Work a drained deploy waits for (or must not wait for), written by the install's own services, so the deploy reads it as a running install would: a build claim held in slot 1 with no build running (as a parked rework or a queued build leaves it), a started review round and its judgment.
if (array_key_exists('hold-a-build', $options)) {
    $services->get(LaneTasks::class)->record('alpha', 7);
    $services->get(BuildSlots::class)->open(1);
    $claimed = $services->get(BuildSlots::class)->claim(Branch::of('alpha', 7, BuildClaimedTask::freshBranchOf(7)), new SlotClaim('alpha', 7, 1, new NativeClock('UTC')->now()));

    exit($claimed ? 0 : 1);
}

// Told to end through a line on stdin, so the test decides when the claim is given back.
$holdTheClaim = static function () use ($options): void {
    if (array_key_exists('until-told', $options)) {
        fgets(STDIN);

        return;
    }

    sleep(600);
};

// The held claims' builds start as a worker starts one, by taking the run lock BuildClaimedTaskHandler holds for the whole run without waiting; --until-told keeps them running.
if (array_key_exists('run-the-builds', $options)) {
    $runs = [];
    foreach ($services->get(CurrentBuildClaims::class)->held() as $claim) {
        $run = $services->get(LockFactory::class)->createLock(BuildClaimedTaskHandler::runLockKeyOf(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt)), ttl: null);
        if (!$run->acquire(blocking: false)) {
            echo "build start refused\n";

            exit(1);
        }

        $runs[] = $run;
    }

    echo "building\n";
    if (array_key_exists('until-told', $options)) {
        $holdTheClaim();
    }

    exit(0);
}

$record = (static fn (LedgerEventKind $kind, object $payload): bool => $services->get(Ledger::class)->append(new LedgerEvent($kind, $services->get('serializer.stored')->serialize($payload, JsonEncoder::FORMAT)))->succeeded());

// Through the install's round admission, because RunReviewRoundHandler opens a round inside it and the deploy's gate must meet the same lock; --until-told holds it, because a round being recorded holds it too.
if (array_key_exists('start-a-round', $options)) {
    try {
        $opened = $services->get(RoundAdmission::class)->whileAdmitted(static function () use ($options, $holdTheClaim, $record): bool {
            if (array_key_exists('until-told', $options)) {
                echo "admitting\n";
                $holdTheClaim();
            }

            return $record(LedgerEventKind::ReviewStarted, new ReviewStarted('round-1', 'alpha', 2, 'feature', 1, 'A task.'));
        });
    } catch (StartRefused $refused) {
        echo 'round refused: ', $refused->decision->value, "\n";

        exit(1);
    }

    echo "round opened\n";

    exit($opened ? 0 : 1);
}

if (array_key_exists('judge-the-round', $options)) {
    exit($record(LedgerEventKind::JudgeDone, new VerdictStepDone('round-1', new FindingIds(), new FindingIds(), [])) ? 0 : 1);
}

if (array_key_exists('lift', $options)) {
    $services->get(DeployOwnership::class)->whileOwned(static function () use ($services): void {
        echo "lifting\n";
        fgets(STDIN);
        echo $services->get(OwnerHolds::class)->lift(SharedHold::Drain) ? "lifted\n" : "nothing lifted\n";
    });

    exit(0);
}

if (array_key_exists('deploy', $options)) {
    assert(is_string($options['deploy']));
    $end = new NativeClock('UTC')->now()->modify($options['deploy']);

    // The installed service claims unless the order is forced: then only its clock is replaced, on the lock directory the install configures.
    $ownership = array_key_exists('hold-clock', $options)
        ? new DeployOwnership($kernel->getContainer()->getParameter('kernel.share_dir').'/deploy', new ReportingClock(true))
        : $services->get(DeployOwnership::class);

    try {
        $ownership->claim(static function () use ($services, $end, $holdTheClaim): void {
            $services->get(OwnerHolds::class)->place(SharedHold::Drain, $end);
            echo "claimed\n";
            $holdTheClaim();
        });
    } catch (DeployInProgress|DeployLockUnreadable $refused) {
        echo 'refused: ', $refused->getMessage(), "\n";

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
