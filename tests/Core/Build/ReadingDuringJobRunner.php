<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Budget\Contract\MeasuredUse;
use Intakt\Core\Budget\Contract\ReadingOutcome;
use Intakt\Core\Budget\Contract\Usage;
use Intakt\Core\Budget\Contract\UsageWindow;
use Intakt\Core\Budget\Contract\WindowReading;
use Intakt\Core\Job\Contract\JobResult;
use Intakt\Core\Job\Contract\JobRunner;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Contract\JobWatcher;
use LogicException;
use Override;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Stores fixed weekly readings while the build job runs, so the tests and the evidence of a build's weekly share need no vendor; nothing stores a live reading yet.
/**
 * @phpstan-type Reading array{after: int, account: string, used: float|int, resets: string}
 */
final readonly class ReadingDuringJobRunner implements JobRunner
{
    public function __construct(
        private JobRunner $jobs,
        private MeasuredUse $measured,
        private ClockInterface $clock,
        // Its content is read at each run, because one test runs several builds with other readings on one container.
        #[Autowire('%env(BUILD_JOB_READINGS)%')]
        private string $file,
    ) {
    }

    #[Override]
    public function run(JobSpec $spec, ?JobWatcher $watcher = null): JobResult
    {
        foreach ($this->readings() as $reading) {
            // Slept on the clock, because readings are stored by the second and one of the start's second counts as the start's own.
            $this->clock->sleep($reading['after']);
            $this->store($reading);
        }

        return $this->jobs->run($spec, $watcher);
    }

    /**
     * @return list<Reading>
     */
    private function readings(): array
    {
        if ('' === $this->file) {
            return [];
        }

        /** @var list<Reading> $readings */
        $readings = json_decode((string) file_get_contents($this->file), true, flags: JSON_THROW_ON_ERROR);

        return $readings;
    }

    /**
     * @param Reading $reading
     */
    private function store(array $reading): void
    {
        $usage = new Usage((float) $reading['used'], $this->clock->now()->modify($reading['resets']));
        $stored = $this->measured->record(new WindowReading(new Account(Provider::ClaudeCode, $reading['account']), UsageWindow::Weekly, $usage));

        if (ReadingOutcome::Recorded !== $stored) {
            throw new LogicException('BUILD_JOB_READINGS holds a reading the store refuses: '.$stored->value);
        }
    }
}
