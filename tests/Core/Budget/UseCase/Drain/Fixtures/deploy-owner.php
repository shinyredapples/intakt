<?php

declare(strict_types=1);

use Intakt\Core\Budget\Contract\SharedHold;
use Intakt\Core\Budget\Infrastructure\DeployInProgress;
use Intakt\Core\Budget\Infrastructure\DeployLockUnreadable;
use Intakt\Core\Budget\Infrastructure\DeployOwnership;
use Intakt\Core\Budget\Infrastructure\OwnerHolds;
use Intakt\Kernel;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Clock\MonotonicClock;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\Dotenv\Dotenv;

// A process of the install for DeployDrainTest, in one of three roles: an owner that holds the container's own DeployOwnership (so the test proves the directory the install shares) until it is killed or told to end; a deploy (--deploy=<end>) that claims it and places its drain until <end>; or a lift (--lift) that holds it, waits for the test's word, then lifts the drain as intakt:undrain does.
require dirname(__DIR__, 6).'/vendor/autoload.php';

new Dotenv()->bootEnv(dirname(__DIR__, 6).'/.env');

$kernel = new Kernel('test', false);
$kernel->boot();
$services = $kernel->getContainer()->get('test.service_container');
$options = getopt('', ['with-child', 'until-told', 'deploy:', 'lift', 'hold-clock']);
assert(false !== $options);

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
    // Reports its first sleep, which only a lock held by another process causes, so the test knows the deploy is inside its wait. With --hold-clock it then stops until told on stdin that the lock was given back and keeps a manual time that only its sleeps advance, so no scheduler delay can spend the two seconds.
    $clock = new class(array_key_exists('hold-clock', $options)) implements ClockInterface {
        private bool $reported = false;

        private int $elapsedMicroseconds = 0;

        private readonly MonotonicClock $clock;

        private readonly DateTimeImmutable $start;

        public function __construct(private readonly bool $manual)
        {
            $this->clock = new MonotonicClock();
            $this->start = $this->clock->now();
        }

        public function now(): DateTimeImmutable
        {
            if (!$this->manual) {
                return $this->clock->now();
            }

            return $this->start->modify(sprintf('+%d microseconds', $this->elapsedMicroseconds));
        }

        public function sleep(float|int $seconds): void
        {
            if (!$this->reported) {
                $this->reported = true;
                echo "waiting\n";

                if ($this->manual) {
                    fgets(STDIN);
                }
            }

            if ($this->manual) {
                $this->elapsedMicroseconds += (int) round($seconds * 1_000_000);

                return;
            }

            $this->clock->sleep($seconds);
        }

        public function withTimeZone(DateTimeZone|string $timezone): static
        {
            return $this;
        }
    };
    assert(is_string($options['deploy']));
    $end = new NativeClock('UTC')->now()->modify($options['deploy']);

    try {
        new DeployOwnership($kernel->getContainer()->getParameter('kernel.share_dir').'/deploy', $clock)->claim(static function () use ($services, $end, $holdTheClaim): void {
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
