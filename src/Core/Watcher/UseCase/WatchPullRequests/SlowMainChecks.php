<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeZone;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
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
    // Strictly over this, so the owner hears of a slow check before CI's time limit cancels one.
    private const int WARNING_MINUTES = 17;

    public function __construct(
        private MainCheckAlerts $alerts,
        private WatcherLedger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws WatcherEventNotRecorded
     */
    public function measured(WatchedProject $project, MainCiRun $run, ?MainCheckDuration $check): void
    {
        if ($check instanceof MainCheckDuration && $check->seconds > self::WARNING_MINUTES * 60 && $this->isNewestSlow($project, $run)) {
            $this->ledger->slowMainCheckMeasured($project->name, $run, $check);
        }
    }

    // Read from the ledger, not the forge's listing, so a failed publication is tried again after newer runs have pushed the attempt out of the listing.
    public function reportNewest(WatchedProject $project): void
    {
        $slow = $this->ledger->newestSlowMainCheck($project->name);

        if (null === $slow) {
            return;
        }

        ['run' => $run, 'check' => $check] = $slow;
        $line = $this->ledger->newestSlowMainCheckReport($project->name);
        $report = $line instanceof RecordedEvent ? PayloadFields::of($line) : null;

        if ([$run->id, $run->attempt] === [$report?->number('run'), $report?->number('attempt')]) {
            return;
        }

        try {
            $issue = $this->alerts->publish($project->name, $this->alertOf($project, $run, $check), $report?->number('issue'));
            $this->ledger->slowMainCheckReported($project->name, $run, $issue);
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited|WatcherEventNotRecorded $failure) {
            $this->logger->warning('The slow check of the main branch of {project} is reported on a later tick, because its issue could not be filed, updated or recorded.', ['project' => $project->name, 'exception' => $failure]);
        }
    }

    // An older attempt measured later writes no line, so it never replaces a newer one.
    private function isNewestSlow(WatchedProject $project, MainCiRun $run): bool
    {
        $standing = $this->ledger->newestSlowMainCheck($project->name)['run'] ?? null;

        return null === $standing || [$run->id, $run->attempt] > [$standing->id, $standing->attempt];
    }

    private function alertOf(WatchedProject $project, MainCiRun $run, MainCheckDuration $check): MainCheckAlert
    {
        $branch = $project->source->base;
        $took = sprintf('%dm %02ds', intdiv($check->seconds, 60), $check->seconds % 60);
        $finished = $check->completedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);

        return new MainCheckAlert(
            sprintf('CI: the check on %s runs over %d minutes', $branch, self::WARNING_MINUTES),
            sprintf("The `check` job of CI run %d (attempt %d) on `%s` took %s, over the %d-minute warning. It finished at %s.\n\nIntakt updates this issue while it is open, each time a newer run on `%s` takes over %d minutes. Close it once the check is fast again; a later slow run then files a new one.", $run->id, $run->attempt, $branch, $took, self::WARNING_MINUTES, $finished, $branch, self::WARNING_MINUTES),
        );
    }
}
