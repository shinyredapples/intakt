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
use Intakt\Core\Outage\Contract\OutageEnded;
use Intakt\Core\Outage\Contract\StepResumed;
use Intakt\Core\Review\Contract\BootOutcome;
use Intakt\Core\Review\Contract\InterruptedStep;
use Intakt\Core\Watcher\Contract\FailingMain;
use Intakt\Core\Watcher\Contract\FailingMains;
use Intakt\Core\Watcher\Contract\HeadPendingCause;
use Intakt\Core\Watcher\Contract\WatcherLineRecorded;
use Intakt\Core\Watcher\Contract\WatcherLineSubject;
use Intakt\Core\Watcher\Domain\BootKey;
use Intakt\Core\Watcher\Domain\FailedBoot;
use Intakt\Core\Watcher\Domain\HeadAdmission;
use Intakt\Core\Watcher\Domain\HeadDecision;
use Intakt\Core\Watcher\Domain\HeadFailure;
use Intakt\Core\Watcher\Domain\StartedRound;
use Intakt\Plugin\Forge\Contract\MainCheckDuration;
use Intakt\Plugin\Forge\Contract\MainCiRun;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Uid\Uuid;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;

final readonly class WatcherLedger
{
    private const string STORE = 'store';
    // Also the description of the head's intakt/review status, so the line and the status tell the owner the same cause.
    public const string CI_CANCELLED_REASON = 'The CI run was cancelled and no newer run replaced it.';
    // Only the lines that set a pull request's watcher state, because the dashboard shows that state from the latest of them.
    private const array STATE_LINES = [
        LedgerEventKind::HeadPending,
        LedgerEventKind::HeadRed,
        LedgerEventKind::HeadFailed,
        LedgerEventKind::HeadHandedOver,
        LedgerEventKind::RoundQueued,
        LedgerEventKind::HeadForgotten,
    ];

    public function __construct(
        private Ledger $ledger,
        private FailingMains $failingMains = new FailingMains(),
        private EventDispatcherInterface $events = new EventDispatcher(),
    ) {
    }

    // Skipped for a green head because the round it starts is recorded instead.
    public function headDecided(string $project, HeadDecision $decision): void
    {
        $kind = match ($decision->admission) {
            HeadAdmission::Pending => LedgerEventKind::HeadPending,
            HeadAdmission::Red, HeadAdmission::CiCancelled, HeadAdmission::FailedBoot => LedgerEventKind::HeadRed,
            HeadAdmission::Green => null,
        };

        if (null !== $kind && !$this->stillRed($project, $decision)) {
            $this->append($kind, $this->headOf($project, $decision) + ['read_again_at' => $decision->readAgainAt?->format(DATE_ATOM)] + $this->bootFailureOf($decision) + $this->cancellationOf($decision), $this->subjectOf($project, $decision->change->id->value));
        }
    }

    // A pending line, so it settles an earlier failure as a pending head does; its cause tells the views it waits for its head, not for CI.
    public function headAwaited(string $project, OpenChange $head, DateTimeImmutable $readAgainAt): void
    {
        $this->append(LedgerEventKind::HeadPending, ['project' => $project, 'change' => $head->id->value, 'head' => $head->head->hash, 'read_again_at' => $readAgainAt->format(DATE_ATOM), 'cause' => HeadPendingCause::HeadNotFetched->value], $this->subjectOf($project, $head->id->value));
    }

    // True when the head's newest state line is a pending line for this commit that waits for CI and whose read-again time has passed; a later line of any state kind, or one recorded at the same moment, settles the wait, so a tie never revives a head. At most one indexed read per state kind, because the listing's transaction holds the write lock and must not scan the ledger's history.
    public function waitsForItsCi(string $project, OpenChange $head, DateTimeImmutable $now): bool
    {
        $subject = $this->subjectOf($project, $head->id->value);
        $pending = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadPending, $subject);

        if (!$pending instanceof RecordedEvent) {
            return false;
        }

        $fields = PayloadFields::of($pending);

        return $head->head->hash === $fields->text('head')
            && HeadPendingCause::HeadNotFetched->value !== $fields->text('cause')
            && $this->isDue($fields->text('read_again_at'), $now)
            && !array_any(self::STATE_LINES, fn (LedgerEventKind $kind): bool => LedgerEventKind::HeadPending !== $kind && $this->recordedSince($pending, $kind, $subject));
    }

    public function roundQueued(StartedRound $round): void
    {
        $this->append(LedgerEventKind::RoundQueued, ['project' => $round->project(), 'change' => $round->change(), 'head' => $round->head(), 'round' => $round->roundId()], $this->subjectOf($round->project(), $round->change()));
    }

    public function verdictsStale(StartedRound $round): void
    {
        $this->append(LedgerEventKind::VerdictsStale, ['project' => $round->project(), 'change' => $round->change(), 'round' => $round->roundId(), 'head' => $round->head()]);
    }

    public function headForgotten(string $project, OpenChange $closed): void
    {
        $this->append(LedgerEventKind::HeadForgotten, ['project' => $project, 'change' => $closed->id->value, 'head' => $closed->head->hash], $this->subjectOf($project, $closed->id->value));
    }

    // For each open pull request whose newest close no reopening names yet, so a close written after a reopening is a new one to undo. Not a state line, because a reopened pull request's head is read again as a new one, and its own state line follows. Two rows per pull request through the kind and subject index, so the check does not grow with the ledger's history; the newest rows of two kinds carry no order between them, which is why the reopening names its close instead.
    /**
     * @param list<OpenChange> $open
     */
    public function reopenedAmong(string $project, array $open): void
    {
        foreach ($open as $change) {
            $subject = $this->subjectOf($project, $change->id->value);
            $close = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadForgotten, $subject);

            if ($close instanceof RecordedEvent && $close->id->toRfc4122() !== $this->closeNamedBy($this->ledger->newestOfKindAbout(LedgerEventKind::HeadReopened, $subject))) {
                $this->append(LedgerEventKind::HeadReopened, ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash, 'close' => $close->id->toRfc4122()], $subject);
            }
        }
    }

    // Names the round, because an approval settles only the findings that round published (WatchedHeads::ownerFindingsOpenAt()).
    public function ownerApprovedHead(string $project, OpenChange $change, string $round): void
    {
        $this->append(LedgerEventKind::OwnerApprovedHead, ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash, 'round' => $round]);
    }

    public function changeHandedToIntakt(string $project, OpenChange $change): void
    {
        $this->append(LedgerEventKind::ChangeHandedToIntakt, ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash]);
    }

    public function handOverPublicationQueued(string $project, OpenChange $change): void
    {
        $this->append(LedgerEventKind::HandOverPublicationQueued, ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash]);
    }

    public function changeNotHandedToIntakt(string $project, OpenChange $change): void
    {
        $this->append(LedgerEventKind::ChangeNotHandedToIntakt, ['project' => $project, 'change' => $change->id->value, 'head' => $change->head->hash]);
    }

    public function headHandedOver(HeadFailure $failure, int $failures, DateTimeImmutable $retryAt): void
    {
        $this->append(LedgerEventKind::HeadHandedOver, $this->failureOf($failure, $failures, $retryAt), $this->subjectOf($failure->project, $failure->head->id->value));
    }

    public function headFailed(HeadFailure $failure, int $failures, DateTimeImmutable $retryAt): void
    {
        $this->append(LedgerEventKind::HeadFailed, $this->failureOf($failure, $failures, $retryAt), $this->subjectOf($failure->project, $failure->head->id->value));
    }

    public function bootResultComputed(BootKey $key, BootOutcome $outcome): void
    {
        $this->append(LedgerEventKind::BootResultComputed, $this->bootResultOf($key, $outcome));
    }

    // Marked, because the board trusts a result read from the store even for a pair it has seen, while a computed line of a seen pair may be a worker that finished late.
    public function bootResultReadFromStore(BootKey $key, BootOutcome $outcome): void
    {
        $this->append(LedgerEventKind::BootResultComputed, $this->bootResultOf($key, $outcome) + ['read_from' => self::STORE]);
    }

    // Read with the board's own rule over the project's lines, because a stored result must be compared with what the board shows, not with the last line, which the board may have passed over.
    public function failingMainOf(string $project): ?FailingMain
    {
        $lines = $this->ledger->readOfKindsMentioning(new Mentions('"project":'.json_encode($project, JSON_THROW_ON_ERROR)), LedgerEventKind::BootResultComputed, LedgerEventKind::MainBootFailed);

        return array_find($this->failingMains->in($lines), static fn (FailingMain $failing): bool => $project === $failing->project);
    }

    // The infrastructure alert of a main that does not boot, so the gate is off for every head of the project until main boots again.
    public function mainBootFailed(BootKey $key, BootOutcome $outcome): void
    {
        $this->append(LedgerEventKind::MainBootFailed, ['project' => $key->project, 'main' => $key->main->hash, 'tool_fingerprint' => $key->toolFingerprint, 'reason' => $outcome->reason]);
    }

    public function headBootSkipped(string $project, HeadDecision $green): void
    {
        $this->append(LedgerEventKind::HeadBootSkipped, $this->headOf($project, $green) + ['cause' => BootGate::UNTRUSTED_AUTHOR]);
    }

    // The head's canary did not pass, so its reviewers run with probes marked unavailable instead of reading a broken tool as findings against the head.
    public function probesUnavailable(string $project, HeadDecision $green, string $reason): void
    {
        $this->append(LedgerEventKind::ProbesUnavailable, $this->headOf($project, $green) + ['reason' => $reason]);
    }

    // An infrastructure alert, because then the probe path is broken for every head; keyed like main's boot result, so a head compares with it.
    public function probePathBrokenAtMain(BootKey $key, string $reason): void
    {
        $this->append(LedgerEventKind::ProbePathBroken, ['project' => $key->project, 'main' => $key->main->hash, 'tool_fingerprint' => $key->toolFingerprint, 'reason' => $reason]);
    }

    // Keyed like main's boot result and its alert, so a head tells a canary of main that passed from one that never ran.
    public function mainCanaryPassed(BootKey $key): void
    {
        $this->append(LedgerEventKind::MainCanaryPassed, ['project' => $key->project, 'main' => $key->main->hash, 'tool_fingerprint' => $key->toolFingerprint]);
    }

    // Read from main's own lines, because a head compares with the canary main ran after its stored pass; null when none is stored yet.
    public function mainCanaryFailed(BootKey $key): ?bool
    {
        $lines = $this->ledger->readOfKindsMentioning(new Mentions('"main":'.json_encode($key->main->hash, JSON_THROW_ON_ERROR)), LedgerEventKind::ProbePathBroken, LedgerEventKind::MainCanaryPassed);
        $failed = null;

        foreach ($lines as $line) {
            $fields = PayloadFields::of($line);

            if ($fields->lacks('change') && $key->project === $fields->text('project') && $key->main->hash === $fields->text('main') && $key->toolFingerprint === $fields->text('tool_fingerprint')) {
                $failed = true === $failed || LedgerEventKind::ProbePathBroken === $line->event->kind;
            }
        }

        return $failed;
    }

    // Only when main's stored canary failed or the install failed on main's lock file, because otherwise the head may have broken its own path.
    public function probePathBrokenAtHead(string $project, HeadDecision $green, string $reason): void
    {
        $this->append(LedgerEventKind::ProbePathBroken, $this->headOf($project, $green) + ['reason' => $reason]);
    }

    // One line per attempt, also for one that ran no check job (null seconds), so the watcher reads the jobs of each attempt once.
    public function mainCheckMeasured(string $project, MainCiRun $run, ?MainCheckDuration $check): void
    {
        $this->append(LedgerEventKind::MainCheckMeasured, ['project' => $project, 'run' => $run->id, 'attempt' => $run->attempt, 'completed_at' => $check?->completedAt->format(DATE_ATOM), 'seconds' => $check?->seconds], $this->mainCheckSubjectOf($project, $run));
    }

    public function mainCheckRecorded(string $project, MainCiRun $run): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::MainCheckMeasured, $this->mainCheckSubjectOf($project, $run)) instanceof RecordedEvent;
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

    // One line per attempt as for main, naming the pull request, so the status can leave out the checks of a pull request closed since.
    public function pullRequestCheckMeasured(PullRequestAttempt $attempt, ?MainCheckDuration $check): void
    {
        $this->append(LedgerEventKind::PullRequestCheckMeasured, ['project' => $attempt->project, 'change' => $attempt->change->id->value, 'head' => $attempt->change->head->hash, 'run' => $attempt->run->id, 'attempt' => $attempt->run->attempt, 'completed_at' => $check?->completedAt->format(DATE_ATOM), 'seconds' => $check?->seconds], $this->pullRequestCheckSubjectOf($attempt));
    }

    public function pullRequestCheckRecorded(PullRequestAttempt $attempt): bool
    {
        return $this->ledger->newestOfKindAbout(LedgerEventKind::PullRequestCheckMeasured, $this->pullRequestCheckSubjectOf($attempt)) instanceof RecordedEvent;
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

    // Only the newest row of each outage kind, because every interruption writes a began row and the resume poll asks every five seconds (maintainer decision 4 of #4362); open unless the newest ended row names the newest began row, so a began row committed after the poll's last read stays open whatever the order of the rows. The ended row is read first, so an end and a newer began committed between the two reads leave the newer outage open instead of pairing the old began with its end.
    public function openOutage(): ?Uuid
    {
        $ended = $this->outageNamedBy($this->ledger->newestOfKind(LedgerEventKind::OutageEnded));
        $began = $this->ledger->newestOfKind(LedgerEventKind::OutageBegan);

        if (!$began instanceof RecordedEvent) {
            return null;
        }

        return $began->id->toRfc4122() === $ended ? null : $began->id;
    }

    public function outageEnded(Uuid $outage, OutageEnded $ended): void
    {
        $this->append(LedgerEventKind::OutageEnded, ['outage' => $outage->toRfc4122(), 'reachability' => $ended->reachability->value, 'since' => $ended->since->format(DATE_ATOM)]);
    }

    // The step is the subject, so the check below reads one row per waiting step.
    public function stepResumed(StepResumed $resumed): void
    {
        $this->append(LedgerEventKind::StepResumed, ['step' => $resumed->step, 'session' => $resumed->session, 'interruption' => $resumed->interruption], $resumed->step);
    }

    // A step resumed for this interruption still waits until a worker takes its message, so it must not be sent again; a later interruption is a new one to resume.
    public function resumeSent(InterruptedStep $step): bool
    {
        $newest = $this->ledger->newestOfKindAbout(LedgerEventKind::StepResumed, $step->step);
        $payload = $newest instanceof RecordedEvent ? json_decode($newest->event->payload, true, 512, JSON_THROW_ON_ERROR) : null;

        return is_array($payload) && $step->interruption === ($payload['interruption'] ?? null);
    }

    // The line that stands for a cancelled head by the rule that writes it once, so a cancellation after another red or a pending line on the same head is a line of its own.
    public function standingCancellation(string $project, HeadDecision $decision): ?Uuid
    {
        return HeadAdmission::CiCancelled === $decision->admission ? $this->standingRed($project, $decision)?->id : null;
    }

    // A red or cancelled head is read every interval (#4780), so its line is written once per head and cause; a tie of recording times writes a line. A promised boot retry too, because a listing that names the head again before its time promises nothing new.
    private function stillRed(string $project, HeadDecision $decision): bool
    {
        return $decision->goesBack() && $decision->isReadAgain() && $this->standingRed($project, $decision) instanceof RecordedEvent;
    }

    private function standingRed(string $project, HeadDecision $decision): ?RecordedEvent
    {
        $subject = $this->subjectOf($project, $decision->change->id->value);
        $red = $this->ledger->newestOfKindAbout(LedgerEventKind::HeadRed, $subject);

        return $red instanceof RecordedEvent && $this->isSameRedOn($red, $decision) && !$this->anyStateLineSince($red, $subject) ? $red : null;
    }

    private function isSameRedOn(RecordedEvent $line, HeadDecision $decision): bool
    {
        $fields = PayloadFields::of($line);
        $sameCause = match ($decision->admission) {
            HeadAdmission::CiCancelled => HeadAdmission::CiCancelled->value === $fields->text('cause'),
            HeadAdmission::FailedBoot => FailedBoot::CAUSE === $fields->text('cause') && $decision->readAgainAt?->format(DATE_ATOM) === $fields->text('read_again_at'),
            default => $fields->lacks('cause'),
        };

        return LedgerEventKind::HeadRed === $line->event->kind && $decision->change->head->hash === $fields->text('head') && $sameCause;
    }

    private function anyStateLineSince(RecordedEvent $red, string $subject): bool
    {
        return array_any(self::STATE_LINES, fn (LedgerEventKind $kind): bool => LedgerEventKind::HeadRed !== $kind && $this->recordedSince($red, $kind, $subject));
    }

    // A line without a readable time counts as due, because a wait that names no time must not be stuck for good.
    private function isDue(?string $readAgainAt, DateTimeImmutable $now): bool
    {
        if (null === $readAgainAt) {
            return true;
        }

        $moment = DateTimeImmutable::createFromFormat(DATE_ATOM, $readAgainAt, new DateTimeZone('UTC'));

        return false === $moment || $moment <= $now;
    }

    private function recordedSince(RecordedEvent $red, LedgerEventKind $kind, string $subject): bool
    {
        $newest = $this->ledger->newestOfKindAbout($kind, $subject);

        return $newest instanceof RecordedEvent && $newest->recordedAt >= $red->recordedAt;
    }

    /**
     * @return array{project: string, main: string, tool_fingerprint: string, state: string, reason: string}
     */
    private function bootResultOf(BootKey $key, BootOutcome $outcome): array
    {
        return ['project' => $key->project, 'main' => $key->main->hash, 'tool_fingerprint' => $key->toolFingerprint, 'state' => $outcome->state->value, 'reason' => $outcome->reason];
    }

    /**
     * @return array{project: string, change: string, head: string, cause: string, failures: int, retry_at: string}
     */
    private function failureOf(HeadFailure $failure, int $failures, DateTimeImmutable $retryAt): array
    {
        return ['project' => $failure->project, 'change' => $failure->head->id->value, 'head' => $failure->head->head->hash, 'cause' => $failure->cause, 'failures' => $failures, 'retry_at' => $retryAt->format(DATE_ATOM)];
    }

    /**
     * @return array{project: string, change: string, head: string}
     */
    private function headOf(string $project, HeadDecision $decision): array
    {
        return ['project' => $project, 'change' => $decision->change->id->value, 'head' => $decision->change->head->hash];
    }

    /**
     * @return array{cause?: string, reason?: string}
     */
    private function bootFailureOf(HeadDecision $decision): array
    {
        return $decision->failedBoot instanceof FailedBoot ? ['cause' => FailedBoot::CAUSE, 'reason' => $decision->failedBoot->reason] : [];
    }

    /**
     * @return array{cause?: string, reason?: string}
     */
    private function cancellationOf(HeadDecision $decision): array
    {
        return HeadAdmission::CiCancelled === $decision->admission ? ['cause' => HeadAdmission::CiCancelled->value, 'reason' => self::CI_CANCELLED_REASON] : [];
    }

    private function subjectOf(string $project, string $change): string
    {
        return WatcherLineSubject::of($project, $change);
    }

    // Length-prefixed, so no project name can run into a run's number.
    private function mainCheckSubjectOf(string $project, MainCiRun $run): string
    {
        return 'main-check:'.strlen($project).':'.$project.':'.$run->id.':'.$run->attempt;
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

    // With the pull request, because the forge associates one run with every open pull request of its head, and each of them shows that check; length-prefixed, because a project name and a change address both come from outside.
    private function pullRequestCheckSubjectOf(PullRequestAttempt $attempt): string
    {
        $change = $attempt->change->id->value;

        return 'pull-request-check:'.strlen($attempt->project).':'.$attempt->project.':'.strlen($change).':'.$change.':'.$attempt->run->id.':'.$attempt->run->attempt;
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

    private function closeNamedBy(?RecordedEvent $reopened): ?string
    {
        return $reopened instanceof RecordedEvent ? PayloadFields::of($reopened)->text('close') : null;
    }

    private function outageNamedBy(?RecordedEvent $ended): ?string
    {
        $payload = $ended instanceof RecordedEvent ? json_decode($ended->event->payload, true, 512, JSON_THROW_ON_ERROR) : null;
        $outage = is_array($payload) ? $payload['outage'] ?? null : null;

        return is_string($outage) ? $outage : null;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function append(LedgerEventKind $kind, array $payload, ?string $subject = null): void
    {
        $result = $this->ledger->append(new LedgerEvent($kind, json_encode($payload, JSON_THROW_ON_ERROR), $subject));

        if (!$result->succeeded()) {
            throw WatcherEventNotRecorded::for($kind->value, (string) $result->failure);
        }

        $this->events->dispatch(new WatcherLineRecorded($kind));
    }
}
