<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeZone;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckAlerts;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Psr\Log\LoggerInterface;

// A check on main over the warning files or updates one issue (#5429), from the recorded durations alone, so a failed publication is tried again on the next tick without reading the jobs again; a failure leaves the rest of the tick as it was.
final readonly class SlowMainChecks
{
    // Strictly over 17 minutes, so the owner hears of a slow check before CI's time limit cancels one.
    public const int WARNING_SECONDS = 17 * 60;

    public function __construct(
        private MainCheckAlerts $alerts,
        private WatcherLedger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    // Only the newest slow attempt, because the issue tells how main runs now, and an older attempt published after it would replace its text.
    /**
     * @param list<MainCiRun> $runs newest first
     */
    public function reportNewestOf(WatchedProject $project, array $runs): void
    {
        foreach ($runs as $run) {
            $check = $this->ledger->measuredMainCheck($project->name, $run);

            if ($check instanceof MainCheckDuration && $check->seconds > self::WARNING_SECONDS) {
                $this->reportOnce($project, $run, $check);

                return;
            }
        }
    }

    private function reportOnce(WatchedProject $project, MainCiRun $run, MainCheckDuration $check): void
    {
        if ($this->ledger->slowMainCheckReportedBefore($project->name, $run)) {
            return;
        }

        try {
            $issue = $this->alerts->publish($project->name, $this->alertOf($project, $run, $check));
            $this->ledger->slowMainCheckReported($project->name, $run, $issue);
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->logger->warning('The slow check of the main branch of {project} is reported on a later tick, because its issue could not be filed, updated or recorded.', ['project' => $project->name, 'exception' => $failure]);
        }
    }

    private function alertOf(WatchedProject $project, MainCiRun $run, MainCheckDuration $check): MainCheckAlert
    {
        $branch = $project->source->base;
        $took = sprintf('%dm %02ds', intdiv($check->seconds, 60), $check->seconds % 60);
        $finished = $check->completedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);

        return new MainCheckAlert(
            sprintf('CI: the check on %s runs over 17 minutes', $branch),
            sprintf("The `check` job of CI run %d (attempt %d) on `%s` took %s, over the 17-minute warning. It finished at %s.\n\nIntakt updates this issue while it is open, each time a newer run on `%s` takes over 17 minutes. Close it once the check is fast again; a later slow run then files a new one.", $run->id, $run->attempt, $branch, $took, $finished, $branch),
        );
    }
}
