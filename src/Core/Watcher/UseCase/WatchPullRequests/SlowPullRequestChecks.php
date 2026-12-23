<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeZone;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\MainCheckAlert;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Psr\Log\LoggerInterface;
use Symfony\Component\Lock\Exception\LockAcquiringException;

// Slow checks on two consecutive heads of one pull request file or update the project's one slow-check issue (#5430), because one slow head can be chance; decided from the recorded durations alone, so a failed publication is tried again on the next tick without asking the forge for the runs.
final readonly class SlowPullRequestChecks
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
    public function measured(PullRequestAttempt $attempt, ?MainCheckDuration $check): void
    {
        if (!$check instanceof MainCheckDuration || !SlowCheckIssue::isAbout($check)) {
            return;
        }

        $change = $attempt->change->id->value;
        $current = new MeasuredHead($attempt->change->head->hash, $attempt->run, $check);
        $earlier = $this->ledger->measuredHeadsOf($attempt->project, $change);
        $previous = $this->headBefore($current, $earlier);

        if ($previous instanceof MeasuredHead && SlowCheckIssue::isAbout($previous->check) && $this->newestOf($current->head, [...$earlier, $current]) === $current) {
            $this->ledger->slowPullRequestCheckMeasured($attempt->project, new SlowHeads($change, $current, $previous));
        }
    }

    // Read from the ledger, not from the open pull requests, so a failed publication is tried again also when no head is due for a listing.
    public function reportNewest(WatchedProject $project): void
    {
        $heads = $this->ledger->newestSlowHeads($project->name);

        if (!$heads instanceof SlowHeads || $this->ledger->slowHeadsReported($project->name, $heads) || !$this->isStillSlow($project, $heads)) {
            return;
        }

        try {
            $this->issue->publish($project->name, $this->alertOf($project, $heads), function (int $issue) use ($project, $heads): void {
                $this->ledger->slowPullRequestCheckReported($project->name, $heads, $issue);
            });
        } catch (ForgeReadFailed|ForgeWriteFailed|ForgeRateLimited|WatcherEventNotRecorded|LockAcquiringException $failure) {
            $this->logger->warning('The slow checks of a pull request of {project} are reported on a later tick, because their issue could not be filed, updated or recorded.', ['project' => $project->name, 'exception' => $failure]);
        }
    }

    // Asked again before each publication, because a rerun of either head can finish within the warning while a failed or busy publication waits for a later tick.
    private function isStillSlow(WatchedProject $project, SlowHeads $heads): bool
    {
        $measured = $this->ledger->measuredHeadsOf($project->name, $heads->change);

        return array_all([$heads->previous, $heads->current], function (MeasuredHead $slow) use ($measured): bool {
            $newest = $this->newestOf($slow->head, [...$measured, $slow]);

            return $newest instanceof MeasuredHead && SlowCheckIssue::isAbout($newest->check);
        });
    }

    // The head measured last before this one, so a shorter check on a head in between interrupts the sequence.
    /**
     * @param list<MeasuredHead> $earlier
     */
    private function headBefore(MeasuredHead $current, array $earlier): ?MeasuredHead
    {
        $before = array_last(array_filter($earlier, static fn (MeasuredHead $measured): bool => $measured->head !== $current->head));

        return $before instanceof MeasuredHead ? $this->newestOf($before->head, $earlier) : null;
    }

    // The newest run and attempt decides for its head, because a forge lists the newest run first and an older one may be measured after it.
    /**
     * @param list<MeasuredHead> $measured
     */
    private function newestOf(string $head, array $measured): ?MeasuredHead
    {
        $ofHead = array_filter($measured, static fn (MeasuredHead $one): bool => $one->head === $head);
        usort($ofHead, static fn (MeasuredHead $one, MeasuredHead $other): int => [$one->run->id, $one->run->attempt] <=> [$other->run->id, $other->run->attempt]);

        return array_last($ofHead);
    }

    // Details of the current head alone, because its run is the one the next push can still make faster.
    /**
     * @throws ForgeRateLimited
     */
    private function alertOf(WatchedProject $project, SlowHeads $heads): MainCheckAlert
    {
        $body = <<<'TEXT'
            The `check` job took over the %1$d-minute warning on two consecutive heads of pull request %2$s:

            - `%3$s` took %4$s
            - `%5$s` before it took %6$s

            %7$s

            Intakt updates this issue while it is open, each time a check on `%8$s` or on two consecutive heads of a pull request takes over %1$d minutes. Close it once the check is fast again; a later slow check then files a new one.
            TEXT;

        return new MainCheckAlert(
            sprintf('CI: the check on a pull request runs over %d minutes', SlowCheckIssue::WARNING_MINUTES),
            sprintf($body, SlowCheckIssue::WARNING_MINUTES, $heads->change, $heads->current->head, $this->tookOf($heads->current), $heads->previous->head, $this->tookOf($heads->previous), $this->details->of($project->name, $heads->current->run), $project->source->base),
        );
    }

    private function tookOf(MeasuredHead $measured): string
    {
        $seconds = $measured->check->seconds;
        $finished = $measured->check->completedAt->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM);

        return sprintf('%dm %02ds in CI run %d (attempt %d). It finished at %s.', intdiv($seconds, 60), $seconds % 60, $measured->run->id, $measured->run->attempt, $finished);
    }
}
