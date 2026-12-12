<?php

declare(strict_types=1);

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Build\UseCase\BuildTask\FinishedClaims;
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
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Dotenv\Dotenv;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

// A process of the install for DeployDrainTest, in one of three roles: an owner that holds the container's own DeployOwnership (so the test proves the directory the install shares) until it is killed or told to end; a deploy (--deploy=<end>) that claims it and places its drain until <end>; or a lift (--lift) that holds it, waits for the test's word, then lifts the drain as intakt:undrain does. Four more roles write the work a drained deploy waits for, then end.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$options = getopt('', ['with-child', 'until-told', 'deploy:', 'lift', 'hold-clock', 'hold-a-build', 'finish-the-builds', 'start-a-round', 'judge-the-round']);
assert(false !== $options);

// Work a drained deploy waits for, written by the install's own services, so the deploy reads it as a running install would: a build claim held in slot 1, its finished mark, a started review round and its judgment.
if (array_key_exists('hold-a-build', $options)) {
    $services->get(LaneTasks::class)->record('alpha', 7);
    $services->get(BuildSlots::class)->open(1);
    $claimed = $services->get(BuildSlots::class)->claim(Branch::of('alpha', 7, BuildClaimedTask::freshBranchOf(7)), new SlotClaim('alpha', 7, 1, new NativeClock('UTC')->now()));

    exit($claimed ? 0 : 1);
}

if (array_key_exists('finish-the-builds', $options)) {
    foreach ($services->get(CurrentBuildClaims::class)->held() as $claim) {
        $services->get(FinishedClaims::class)->markFinished(new BuildClaimedTask($claim->project, $claim->task, $claim->slot, $claim->claimedAt));
    }

    exit(0);
}

if (array_key_exists('start-a-round', $options) || array_key_exists('judge-the-round', $options)) {
    [$kind, $payload] = array_key_exists('start-a-round', $options)
        ? [LedgerEventKind::ReviewStarted, new ReviewStarted('round-1', 'alpha', 2, 'feature', 1, 'A task.')]
        : [LedgerEventKind::JudgeDone, new VerdictStepDone('round-1', new FindingIds(), new FindingIds(), [])];
    $appended = $services->get(Ledger::class)->append(new LedgerEvent($kind, $services->get('serializer.stored')->serialize($payload, JsonEncoder::FORMAT)));

    exit($appended->succeeded() ? 0 : 1);
}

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
