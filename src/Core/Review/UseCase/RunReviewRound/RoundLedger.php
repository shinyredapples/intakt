<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Outage\Contract\OutageBegan;
use Intakt\Core\Outage\Contract\StepInterrupted;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\CatchUpOwed;
use Intakt\Core\Review\Contract\CatchUpRunRequested;
use Intakt\Core\Review\Contract\CatchUpTaskSettled;
use Intakt\Core\Review\Contract\CatchUpTaskUnfiled;
use Intakt\Core\Review\Contract\DecidedFindings;
use Intakt\Core\Review\Contract\EscalationReviewFailed;
use Intakt\Core\Review\Contract\EscalationVerdictKept;
use Intakt\Core\Review\Contract\EscalationVerdictReused;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FollowUp;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\P1Keys;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\RecurringP1Found;
use Intakt\Core\Review\Contract\RecurringP1HandedOver;
use Intakt\Core\Review\Contract\RequestedRound;
use Intakt\Core\Review\Contract\ReviewerBlocked;
use Intakt\Core\Review\Contract\ReviewerFailed;
use Intakt\Core\Review\Contract\ReviewerFindingsRecorded;
use Intakt\Core\Review\Contract\ReviewerStarted;
use Intakt\Core\Review\Contract\ReviewerStopped;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\Review\Contract\VerdictStepFailed;
use Intakt\Core\Review\Domain\CountedVotes;
use Intakt\Core\Review\Domain\OnePerPlace;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\FindingKeys;
use Intakt\Core\Review\Infrastructure\SettledCode;
use Intakt\Core\Review\UseCase\HandBudgetHeadToLanding\BudgetHeadSettled;
use Intakt\Core\ReviewerForLoop\Contract\ProjectModes;
use Intakt\Plugin\Vendor\Contract\VendorReview;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;

// Called inside the caller's transaction, so a refused event rolls the move it reports back with it.
final readonly class RoundLedger
{
    public function __construct(
        private Ledger $ledger,
        private ProjectModes $modes,
        #[Target('stored')]
        private SerializerInterface $serializer,
        private TierResolver $tiers,
        private Redactor $redactor,
        private FindingKeys $keys,
        private SettledCode $code,
    ) {
    }

    // The repository, base, task, quorum, labels and left-out reason go with the start, because the dashboard starts the change's next round and shows its outcome from the ledger alone, and ledger rows are never back-filled.
    public function reviewStarted(ReviewRound $round, QuorumPolicy $quorum, RequestedRound $requested): void
    {
        $this->append(LedgerEventKind::ReviewStarted, new ReviewStarted(
            $round->id()->toRfc4122(),
            $round->project(),
            count($round->reviewers()),
            $round->change(),
            $round->number(),
            $round->task(),
            $requested->source?->repository,
            $requested->source?->base,
            $quorum,
            [] === [...$requested->labels] ? null : $requested->labels,
            $requested->publishedTextLeftOut,
        ));
    }

    // The model goes with the start, because the dashboard names a reviewer by it from the ledger alone and a later change of the tier's model must not rename it.
    public function reviewerStarted(RoundReviewer $reviewer): void
    {
        $this->append(LedgerEventKind::ReviewerStarted, new ReviewerStarted(...$this->identify($reviewer), model: $this->modelOf($reviewer)), $this->subjectOf($reviewer));
    }

    // Only when the stored owner findings change, so a publication taken again (a retry, an owner ask) keeps the moment an approval is counted from; skipped for a round whose head cannot be read, which no owner can approve.
    public function ownerFindingsPublished(ReviewRound $round, ?OwnerFindings $before): void
    {
        $now = $round->publishedOwnerFindings();
        $head = $round->headHash();

        if ($before === $now || !$now instanceof OwnerFindings || null === $head) {
            return;
        }

        $this->append(LedgerEventKind::OwnerFindingsPublished, new OwnerFindingsPublished($round->id()->toRfc4122(), $round->project(), $round->change(), $head, $now->value));
    }

    // By the round's id as the payload stores it, because a release before this line existed published rounds without one, and the watcher awaits no approval of a round without its line.
    public function listsOwnerFindingsOf(ReviewRound $round): bool
    {
        $mention = new Mentions('"round":'.json_encode($round->id()->toRfc4122(), JSON_THROW_ON_ERROR));

        return [] !== iterator_to_array($this->ledger->readOfKindsMentioning($mention, LedgerEventKind::OwnerFindingsPublished), false);
    }

    // The mode goes with each verdict, because the mode of its moment is lost once the project is switched; so does a pinned fallback, because no catch-up row names the router provider that answered.
    public function verdictReceived(RoundReviewer $reviewer, VendorReview $review): void
    {
        $verdict = $review->verdict;
        $this->append(LedgerEventKind::VerdictReceived, new VerdictReceived(
            ...$this->identify($reviewer),
            decision: $verdict->verdict,
            findings: count($verdict->findings),
            mode: $this->modes->of($reviewer->round()->project()),
            reason: $verdict->blockedReason(),
            fallbackModel: $review->fallbackModel,
            fallbackFor: $review->fallbackFor,
            proof: $verdict->proof(),
        ), $this->subjectOf($reviewer));
    }

    // Under the ids of the change's finding ledger, because those are the ids the act list and the judge's merges name, so the dashboard can tell which reviewers reported an act entry.
    public function reviewerFindingsRecorded(ReportedFindings $reported): void
    {
        $this->append(LedgerEventKind::ReviewerFindingsRecorded, new ReviewerFindingsRecorded(
            $reported->reviewer->round()->id()->toRfc4122(),
            $reported->reviewer->id()->toRfc4122(),
            new FindingIds(...$reported->findings),
            array_map(Severity::from(...), $reported->severities),
        ));
    }

    // Written with the verdict in one transaction, so a substitute's verdict never counts without its owed catch-up; the substitute's model goes with it, because the dashboard then names the reviewer by the model that answered.
    public function catchUpOwed(RoundReviewer $reviewer, Provider $substitute, ?string $model = null): void
    {
        $this->append(LedgerEventKind::CatchUpOwed, new CatchUpOwed(
            ...$this->identify($reviewer),
            substitute: $substitute,
            model: $model ?? $this->substituteModelOf($reviewer, $substitute),
        ), $this->subjectOf($reviewer));
    }

    // Without those already due, because two pushes of one reviewed head can both be read back as landed. By the round's id in the payload, because rows written before #4859 have no subject.
    /**
     * @return list<RoundReviewer>
     */
    public function reviewersOwingACatchUp(ReviewRound $round): array
    {
        $owing = array_diff($this->reviewersNamedBy(LedgerEventKind::CatchUpOwed, $round), $this->reviewersNamedBy(LedgerEventKind::CatchUpDue, $round));

        return array_values(array_filter($round->reviewers(), static fn (RoundReviewer $reviewer): bool => in_array($reviewer->id()->toRfc4122(), $owing, true)));
    }

    public function catchUpDue(CatchUpDue $due): void
    {
        $this->append(LedgerEventKind::CatchUpDue, $due, $due->round);
    }

    // Redacted, because the answer is model text that may quote a held credential, and no publication redacts this row later; a reason of Intakt's own is key-safe already.
    public function catchUpEnded(CatchUpEnded $ended): void
    {
        $redact = $this->redactor->redact(...);

        $this->append(LedgerEventKind::CatchUpEnded, new CatchUpEnded(
            $ended->round,
            $ended->reviewer,
            $ended->run,
            $ended->decision,
            array_map(static fn (Finding $finding): Finding => $finding->redactedWith($redact), $ended->findings),
            array_map(static fn (FollowUpNote $note): FollowUpNote => new FollowUpNote($redact($note->text)), $ended->followUps),
            $ended->reason,
            $ended->account,
        ), $ended->round);
    }

    public function catchUpRunRequested(CatchUpRunRequested $requested): void
    {
        $this->append(LedgerEventKind::CatchUpRunRequested, $requested, $requested->round);
    }

    public function catchUpTaskSettled(CatchUpTaskSettled $settled): void
    {
        $this->append(LedgerEventKind::CatchUpTaskSettled, $settled, $settled->round);
    }

    // Redacted, because the reason is a forge's failure, goes on to the owner's phone and no publication redacts this row later.
    public function catchUpTaskUnfiled(CatchUpTaskUnfiled $unfiled): void
    {
        $this->append(LedgerEventKind::CatchUpTaskUnfiled, new CatchUpTaskUnfiled(
            $unfiled->round,
            $unfiled->reviewer,
            $unfiled->run,
            $this->redactor->redact($unfiled->reason),
            $unfiled->triedAt,
        ), $unfiled->round);
    }

    public function reviewerFailed(RoundReviewer $reviewer, string $failure, ?string $cause = null): void
    {
        $this->append(LedgerEventKind::ReviewerFailed, new ReviewerFailed(
            ...$this->identify($reviewer),
            failure: $failure,
            reason: $cause,
        ), $this->subjectOf($reviewer));
    }

    public function reviewerBlocked(RoundReviewer $reviewer, string $reason): void
    {
        $this->append(LedgerEventKind::ReviewerBlocked, new ReviewerBlocked(...$this->identify($reviewer), reason: $reason), $this->subjectOf($reviewer));
    }

    // Answers every stop request of this reviewer recorded before it, because the ledger orders them by place.
    public function reviewerStopped(RoundReviewer $reviewer): void
    {
        $this->append(LedgerEventKind::ReviewerStopped, new ReviewerStopped(...$this->identify($reviewer)), $this->subjectOf($reviewer));
    }

    // Both rows for each interrupted step, because the outage is told only by the step that met it; the round is the subject, so a round's rows are read through the index.
    public function stepInterrupted(RoundReviewer $reviewer, DateTimeImmutable $now): void
    {
        $step = new StepInterrupted($reviewer->id()->toRfc4122(), $reviewer->agentSessionId());
        $round = $reviewer->round()->id()->toRfc4122();

        $this->append(LedgerEventKind::OutageBegan, OutageBegan::offline($step, $now), $round);
        $this->append(LedgerEventKind::StepInterrupted, $step, $round);
    }

    // The only trace of a judging that failed for good, because Messenger dispatches its failure message instead of parking it in the failure transport.
    public function judgingFailed(ReviewRound $round): void
    {
        $this->append(LedgerEventKind::JudgingFailed, new VerdictStepFailed($round->id()->toRfc4122()));
    }

    // The judged findings go with the call, because the dashboard renders from the ledger alone and needs what each act id stands for.
    public function judgeDone(ReviewRound $round, DecidedFindings $judged, CountedVotes $votes): void
    {
        $act = array_map(static fn (Finding $finding): string => $finding->id, $judged->actList);

        $this->append(LedgerEventKind::JudgeDone, new VerdictStepDone(
            $round->id()->toRfc4122(),
            new FindingIds(...$act),
            new FindingIds(...array_map(static fn (FollowUp $followUp): string => $followUp->finding->id, $judged->followUps)),
            $this->recordedFindings($round, $judged, $act),
            $judged->dropped,
            $judged->sameCause,
            $votes->votes,
            $this->p1KeysOf($round, $judged),
            $judged->fallback,
            $judged->path,
            $votes->openP2s,
            $votes->budget,
        ));
    }

    public function judgeKept(VerdictStepDone $kept): void
    {
        $this->append(LedgerEventKind::JudgeDone, $kept);
    }

    public function recurringP1Found(RecurringP1Found $found): void
    {
        $this->append(LedgerEventKind::RecurringP1Found, $found);
    }

    public function recurringP1HandedOver(RecurringP1HandedOver $handedOver): void
    {
        $this->append(LedgerEventKind::RecurringP1HandedOver, $handedOver);
    }

    public function escalationVerdictReused(EscalationVerdictReused $reused): void
    {
        $this->append(LedgerEventKind::EscalationVerdictReused, $reused);
    }

    public function escalationReviewed(EscalationVerdictKept $reviewed): void
    {
        $this->append(LedgerEventKind::EscalationReviewed, $reviewed);
    }

    public function escalationFailed(EscalationReviewFailed $failed): void
    {
        $this->append(LedgerEventKind::EscalationFailed, $failed);
    }

    // About its round, because every read of a budget head's review asks for this one row.
    public function budgetHeadSettled(BudgetHeadSettled $settled): void
    {
        $this->append(LedgerEventKind::BudgetHeadSettled, $settled, $settled->round);
    }

    /**
     * @return list<string>
     */
    private function reviewersNamedBy(LedgerEventKind $kind, ReviewRound $round): array
    {
        $id = $round->id()->toRfc4122();
        $reviewers = [];
        foreach ($this->ledger->readOfKindsMentioning(new Mentions($id), $kind) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $reviewer = $fields->text('round') === $id ? $fields->text('reviewer') : null;
            if (null !== $reviewer) {
                $reviewers[] = $reviewer;
            }
        }

        return $reviewers;
    }

    // An act entry is recorded as the act list holds it (highest severity, merged ids), so the review page shows it the way the console does; the merged findings stay recorded for their ids, each with its own judge's note, because the act list read back (StoredFindings::actListOf()) gives an entry its own note or else the first of a finding it merged.
    /**
     * @param list<string> $act
     *
     * @return list<VerdictStepDoneFinding>
     */
    private function recordedFindings(ReviewRound $round, DecidedFindings $judged, array $act): array
    {
        $findings = $judged->findings;
        $entries = [];
        foreach (new OnePerPlace()->actList($findings, $act, iterator_to_array($judged->sameCause)) as $entry) {
            $entries[$entry->id] = $entry;
        }

        $shown = array_map(static fn (Finding $finding): Finding => $entries[$finding->id] ?? $finding, $findings);

        return array_map(fn (Finding $finding): VerdictStepDoneFinding => $this->recorded($finding, $judged, $round), $shown);
    }

    // The title and kind are the reviewer's own, and a merged act entry carries its survivor's, because OnePerPlace builds the entry on the surviving finding.
    private function recorded(Finding $finding, DecidedFindings $judged, ReviewRound $round): VerdictStepDoneFinding
    {
        return new VerdictStepDoneFinding(
            $finding->id,
            $finding->severity,
            $finding->text,
            $finding->merged,
            $finding->file,
            $finding->line,
            $this->storedNote($judged->notes->noteOf($finding->id)),
            $finding->gate_gap,
            $finding->title,
            $finding->kind,
            $this->codeHashOf($finding, $round),
        );
    }

    // Keyed at the head the round judged, because only the reviewed checkout holds the files a P1 named as the reviewers saw them.
    private function p1KeysOf(ReviewRound $round, DecidedFindings $judged): P1Keys
    {
        $keys = new P1Keys();

        foreach ($judged->findings as $finding) {
            if (Severity::P1 === $finding->severity) {
                $keys = $keys->with($finding->id, $this->keys->of($finding, $round->checkoutRoot())?->value);
            }
        }

        return $keys;
    }

    // Redacted and then trimmed, because the note is model text that may quote a held credential, and a credential held with edge whitespace leaves that whitespace behind.
    private function storedNote(?string $note): ?string
    {
        if (null === $note) {
            return null;
        }

        $stored = trim($this->redactor->redact($note));

        return '' === $stored ? null : $stored;
    }

    // Only a P1's, because only a P1 recurs and goes to the escalation review, whose rejection is settled with this hash after the checkout is gone.
    private function codeHashOf(Finding $finding, ReviewRound $round): ?string
    {
        if (Severity::P1 !== $finding->severity || null === $finding->file) {
            return null;
        }

        return $this->code->inRoot($round->checkoutRoot(), $finding->file)?->hash;
    }

    // The first substitute on that provider when the vendor named no model, because the vendor tries another provider's substitutes in order and an outage takes that whole provider out.
    private function substituteModelOf(RoundReviewer $reviewer, Provider $substitute): ?string
    {
        try {
            $substitutes = $this->tiers->substitutes($reviewer->round()->project(), $reviewer->tier());
        } catch (TierResolutionFailure) {
            return null;
        }

        return array_find($substitutes, static fn (ResolvedModel $model): bool => $substitute === $model->provider)?->model;
    }

    /**
     * @return array{round: string, reviewer: string, role: string, tier: Tier}
     */
    private function identify(RoundReviewer $reviewer): array
    {
        return ['round' => $reviewer->round()->id()->toRfc4122(), 'reviewer' => $reviewer->id()->toRfc4122(), 'role' => $reviewer->roleName(), 'tier' => $reviewer->tier()];
    }

    // A tier that does not resolve still records the start, without a model, because the reviewer's own call then fails on its usual path.
    private function modelOf(RoundReviewer $reviewer): ?string
    {
        try {
            return $this->tiers->resolve($reviewer->round()->project(), $reviewer->tier())->model;
        } catch (TierResolutionFailure) {
            return null;
        }
    }

    // Every row of a reviewer is appended about its round, because the board then reads the rows of the rounds it shows through the subject index without loading any other round's (#4859).
    private function subjectOf(RoundReviewer $reviewer): string
    {
        return $reviewer->round()->id()->toRfc4122();
    }

    private function append(LedgerEventKind $kind, ReviewStarted|ReviewerStarted|VerdictReceived|CatchUpOwed|CatchUpDue|CatchUpEnded|CatchUpRunRequested|CatchUpTaskSettled|CatchUpTaskUnfiled|ReviewerFailed|ReviewerBlocked|ReviewerStopped|VerdictStepDone|VerdictStepFailed|ReviewerFindingsRecorded|RecurringP1Found|RecurringP1HandedOver|EscalationVerdictReused|EscalationVerdictKept|EscalationReviewFailed|OutageBegan|StepInterrupted|OwnerFindingsPublished|BudgetHeadSettled $payload, ?string $subject = null): void
    {
        $result = $this->ledger->append(new LedgerEvent($kind, $this->serializer->serialize($payload, JsonEncoder::FORMAT), $subject));

        if (!$result->succeeded()) {
            throw ReviewEventNotRecorded::for($kind->value, $result);
        }
    }
}
