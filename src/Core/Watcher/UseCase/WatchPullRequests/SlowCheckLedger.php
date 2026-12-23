<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\UseCase\WatchPullRequests;

use DateTimeImmutable;
use DateTimeZone;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;

// The lines about slow checks and their one issue, apart from `WatcherLedger` and without its announcement, because no page shows them.
final readonly class SlowCheckLedger
{
    public function __construct(private Ledger $ledger)
    {
    }

    // Kept in a line of its own under the project, so the newest slow attempt is one row to read.
    public function slowMainCheckMeasured(string $project, MainCiRun $run, MainCheckDuration $check): void
    {
        $this->append(LedgerEventKind::SlowMainCheckMeasured, ['project' => $project, 'run' => $run->id, 'attempt' => $run->attempt, 'completed_at' => $check->completedAt->format(DATE_ATOM), 'seconds' => $check->seconds], $this->slowMainCheckSubjectOf($project));
    }

    // None also for a line that cannot be read back, because an alert needs its run and duration, and the next slow attempt then writes a fresh line.
    /**
     * @return ?array{run: MainCiRun, check: MainCheckDuration}
     */
    public function newestSlowMainCheck(string $project): ?array
    {
        $line = $this->ledger->newestOfKindAbout(LedgerEventKind::SlowMainCheckMeasured, $this->slowMainCheckSubjectOf($project));

        return $line instanceof RecordedEvent ? $this->checkIn(PayloadFields::of($line)) : null;
    }

    // Written once the issue was filed or updated, under the project, so the newest report is one row that names its attempt and its issue.
    public function slowMainCheckReported(string $project, MainCiRun $run, int $issue): void
    {
        $this->append(LedgerEventKind::SlowMainCheckReported, ['project' => $project, 'run' => $run->id, 'attempt' => $run->attempt, 'issue' => $issue], $this->slowMainCheckSubjectOf($project));
    }

    public function newestSlowMainCheckReport(string $project): ?RecordedEvent
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::SlowMainCheckReported, $this->slowMainCheckSubjectOf($project));
    }

    // In the order they were measured, across the pull request's heads; an attempt without a duration is left out, because it says nothing about how long the check runs. The text finds the rows and the fields decide, because another project may watch the same pull request.
    /**
     * @return list<MeasuredHead>
     */
    public function measuredHeadsOf(string $project, string $change): array
    {
        $heads = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions('"change":'.json_encode($change, JSON_THROW_ON_ERROR)), LedgerEventKind::PullRequestCheckMeasured) as $line) {
            $fields = PayloadFields::of($line);
            $head = [$project, $change] === [$fields->text('project'), $fields->text('change')] ? $this->measuredHeadIn($fields) : null;

            if ($head instanceof MeasuredHead) {
                $heads[] = $head;
            }
        }

        return $heads;
    }

    // Kept under the project like main's slow line, so the newest slow pair of any of its pull requests is one row to read.
    public function slowPullRequestCheckMeasured(string $project, SlowHeads $heads): void
    {
        $this->append(LedgerEventKind::SlowPullRequestCheckMeasured, ['project' => $project, 'change' => $heads->change] + $this->fieldsOf($heads->current) + ['previous' => $this->fieldsOf($heads->previous)], $this->slowPullRequestCheckSubjectOf($project));
    }

    // None also for a line that cannot be read back, because the issue needs both heads, and the next slow head then writes a fresh line.
    public function newestSlowHeads(string $project): ?SlowHeads
    {
        $line = $this->ledger->newestOfKindAbout(LedgerEventKind::SlowPullRequestCheckMeasured, $this->slowPullRequestCheckSubjectOf($project));

        if (!$line instanceof RecordedEvent) {
            return null;
        }

        $fields = PayloadFields::of($line);
        [$change, $current, $previous] = [$fields->text('change'), $this->measuredHeadIn($fields), $this->measuredHeadIn($fields->within('previous'))];

        return null === $change || !$current instanceof MeasuredHead || !$previous instanceof MeasuredHead ? null : new SlowHeads($change, $current, $previous);
    }

    // Written once the issue was filed or updated, naming the attempt that completed the pair, so the same pair is reported once.
    public function slowPullRequestCheckReported(string $project, SlowHeads $heads, int $issue): void
    {
        $this->append(LedgerEventKind::SlowPullRequestCheckReported, ['project' => $project, 'change' => $heads->change, 'head' => $heads->current->head, 'run' => $heads->current->run->id, 'attempt' => $heads->current->run->attempt, 'issue' => $issue], $this->slowPullRequestCheckSubjectOf($project));
    }

    public function slowHeadsReported(string $project, SlowHeads $heads): bool
    {
        $line = $this->ledger->newestOfKindAbout(LedgerEventKind::SlowPullRequestCheckReported, $this->slowPullRequestCheckSubjectOf($project));

        if (!$line instanceof RecordedEvent) {
            return false;
        }

        $fields = PayloadFields::of($line);

        return [$heads->change, $heads->current->head, $heads->current->run->id, $heads->current->run->attempt] === [$fields->text('change'), $fields->text('head'), $fields->number('run'), $fields->number('attempt')];
    }

    // Of the report recorded last, whether main's or a pull request's, because both write the project's one issue; of two recorded in the same moment the higher number, because the forge numbers a later issue higher.
    public function newestSlowCheckIssue(string $project): ?int
    {
        $reports = array_filter([$this->newestSlowMainCheckReport($project), $this->ledger->newestOfKindAbout(LedgerEventKind::SlowPullRequestCheckReported, $this->slowPullRequestCheckSubjectOf($project))]);
        $issues = array_map(static fn (RecordedEvent $report): array => [$report->recordedAt, PayloadFields::of($report)->number('issue')], array_values($reports));
        sort($issues);

        return array_last($issues)[1] ?? null;
    }

    private function slowMainCheckSubjectOf(string $project): string
    {
        return 'slow-main-check:'.$project;
    }

    /**
     * @return ?array{run: MainCiRun, check: MainCheckDuration}
     */
    private function checkIn(PayloadFields $fields): ?array
    {
        [$run, $attempt, $seconds] = [$fields->number('run'), $fields->number('attempt'), $fields->number('seconds')];
        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $fields->text('completed_at') ?? '', new DateTimeZone('UTC'));

        return in_array(null, [$run, $attempt, $seconds], true) || false === $moment ? null : ['run' => new MainCiRun($run, $attempt), 'check' => new MainCheckDuration($moment, $seconds)];
    }

    private function measuredHeadIn(PayloadFields $fields): ?MeasuredHead
    {
        $head = $fields->text('head');
        $check = $this->checkIn($fields);

        return null === $head || null === $check ? null : new MeasuredHead($head, $check['run'], $check['check']);
    }

    /**
     * @return array{head: string, run: int, attempt: int, completed_at: string, seconds: int}
     */
    private function fieldsOf(MeasuredHead $measured): array
    {
        return ['head' => $measured->head, 'run' => $measured->run->id, 'attempt' => $measured->run->attempt, 'completed_at' => $measured->check->completedAt->format(DATE_ATOM), 'seconds' => $measured->check->seconds];
    }

    private function slowPullRequestCheckSubjectOf(string $project): string
    {
        return 'slow-pull-request-check:'.$project;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload, string $subject): void
    {
        $result = $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), $subject));

        if (!$result->succeeded()) {
            throw WatcherEventNotRecorded::for($kind->value, (string) $result->failure);
        }
    }
}
