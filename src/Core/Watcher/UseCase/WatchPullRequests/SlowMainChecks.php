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
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;

// A check on main over the warning files or updates one issue (#5429), decided from the recorded durations alone, so a failed publication is tried again on the next tick without measuring the attempt again; a failure leaves the rest of the tick as it was.
final readonly class SlowMainChecks
{
    public function __construct(
        private SlowCheckIssue $issue,
        private SlowCheckDetails $details,
        private SlowCheckLedger $ledger,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @throws WatcherEventNotRecorded
     */
    public function measured(WatchedProject $project, MainCiRun $run, ?MainCheckDuration $check): void
    {
        if ($check instanceof MainCheckDuration && SlowCheckIssue::isAbout($check) && $this->isNewestSlow($project, $run)) {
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
            $this->issue->publish($project->name, $this->alertOf($project, $run, $check), function (int $issue) use ($project, $run): void {
                $this->ledger->slowMainCheckReported($project->name, $run, $issue);
            });
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited|WatcherEventNotRecorded|LockAcquiringException $failure) {
            $this->logger->warning('The slow check of the main branch of {project} is reported on a later tick, because its issue could not be filed, updated or recorded.', ['project' => $project->name, 'exception' => $failure]);
        }
    }

    // An older attempt measured later writes no line, so it never replaces a newer one.
    private function isNewestSlow(WatchedProject $project, MainCiRun $run): bool
    {
        $standing = $this->ledger->newestSlowMainCheck($project->name)['run'] ?? null;

        return null === $standing || [$run->id, $run->attempt] > [$standing->id, $standing->attempt];
    }

    /**
     * @throws ForgeRateLimited
     */
    private function alertOf(WatchedProject $project, MainCiRun $run, MainCheckDuration $check): MainCheckAlert
    {
        $branch = $project->source->base;
        $took = sprintf('%dm %02ds', intdiv($check->seconds, 60), $check->seconds % 60);
        $finished = $check->completedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);

        return new MainCheckAlert(
            sprintf('CI: the check on %s runs over %d minutes', $branch, SlowCheckIssue::WARNING_MINUTES),
            sprintf("The `check` job of CI run %d (attempt %d) on `%s` took %s, over the %d-minute warning. It finished at %s.\n\n%s\n\nIntakt updates this issue while it is open, each time a newer run on `%s` takes over %d minutes. Close it once the check is fast again; a later slow run then files a new one.", $run->id, $run->attempt, $branch, $took, SlowCheckIssue::WARNING_MINUTES, $finished, $this->details->of($project->name, $run), $branch, SlowCheckIssue::WARNING_MINUTES),
        );
    }
}
