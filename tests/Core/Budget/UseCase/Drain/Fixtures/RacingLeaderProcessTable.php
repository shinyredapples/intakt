<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use RuntimeException;

// A process table that has the detached leader of deploy-command.php fork and exit between one listing and its reads, because no real race can be timed to hit that gap.
final class RacingLeaderProcessTable extends WrappedProcessTable
{
    public const string SCHEME = 'racing';

    // Names the variable with the folder through which the test, the leader and this table agree on the order.
    public const string RACE = 'INTAKT_TEST_RACE';

    private const int SECONDS_TO_WAIT = 20;

    protected function listed(string $folder, array $entries): array
    {
        $race = (string) getenv(self::RACE);

        // The listing before the launch does not count, because no leader runs yet.
        if (!is_file($race.'/leader')) {
            return $entries;
        }

        // The count lives in the folder, because the stream layer builds a new wrapper for every listing.
        $listing = 1 + (int) @file_get_contents($race.'/listings');
        file_put_contents($race.'/listings', (string) $listing);

        if ((int) file_get_contents($race.'/listing') === $listing) {
            $this->letTheLeaderForkAndExit($race);
        }

        return $entries;
    }

    private function letTheLeaderForkAndExit(string $race): void
    {
        $leader = '/proc/'.(int) file_get_contents($race.'/leader').'/stat';
        touch($race.'/fork');
        $until = hrtime(true) + self::SECONDS_TO_WAIT * 1_000_000_000;

        // A leader no one has reaped yet is a zombie, which runs nothing either.
        while (!is_file($race.'/child') || 1 === preg_match('/^\d+ \(.*\) [^ZX] /s', (string) @file_get_contents($leader))) {
            if (hrtime(true) >= $until) {
                throw new RuntimeException('The detached leader did not fork and exit in time.');
            }

            usleep(1000);
            clearstatcache();
        }
    }
}
