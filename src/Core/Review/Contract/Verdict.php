<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\Serializer\Attribute\Ignore;
use Symfony\Component\Validator\Constraints\Valid;

// Stored through Infrastructure\ReviewerAnswer\Verdict, which owns the reviewer's answer format and the stored round JSON, so the typed resolved and follow_ups lists are written as lists of strings.
final readonly class Verdict
{
    // Kept although no verdict is given it any more, because rounds recorded before still hold it and must stay failed reviews.
    public const string INVALID_OUTPUT = 'invalid-output';
    public const string INCOMPLETE_STREAM = 'incomplete-stream';
    public const string UNREAD_APPROVAL = 'unread-approval';
    public const string NO_TOOLS = 'no-tools';
    public const string CUT_APPROVAL = 'cut-approval';
    public const string REVIEWER_STOPPED = 'reviewer-stopped';
    private const array FAILED_REVIEWS = [self::INVALID_OUTPUT, self::INCOMPLETE_STREAM, self::UNREAD_APPROVAL, self::NO_TOOLS, self::CUT_APPROVAL, self::REVIEWER_STOPPED];

    /**
     * @param list<Finding>         $findings
     * @param list<ResolvedFinding> $resolved
     * @param list<FollowUpNote>    $follow_ups
     */
    public function __construct(
        public Decision $verdict,
        #[Valid]
        public array $findings,
        public array $resolved,
        public array $follow_ups,
        // Ignored by the serializer and the schema, so neither a model's answer nor its finding ids can claim Intakt's origin; only the failure constructors below set it.
        #[Ignore]
        private VerdictOrigin $origin = VerdictOrigin::Reviewer,
        // Ignored like the origin, so no answer can claim a proof; only the vendor's check that counted the approval sets it.
        #[Ignore]
        private ?ApprovalProof $proof = null,
        // Set when the review's input was cut, so a dissent that could converge gets no proof and never stands in for an approval; ignored like the proof.
        #[Ignore]
        private ReviewInput $input = ReviewInput::Whole,
        // None when the reviewer gave no valid class, because that must count as loosening and not fail the review.
        public ?ProtectedClass $protected = null,
        public ?string $protected_reason = null,
    ) {
    }

    /**
     * @param list<Finding> $findings
     */
    public function withFindings(array $findings): self
    {
        return clone ($this, ['findings' => $findings]);
    }

    /**
     * @param list<ResolvedFinding> $resolved
     */
    public function withResolved(array $resolved): self
    {
        return clone ($this, ['resolved' => $resolved]);
    }

    // Refused for a dissent whose input was cut, because the split counts a proven dissent as an approval and a cut input must never approve.
    public function provedBy(ApprovalProof $proof): self
    {
        return ReviewInput::Cut === $this->input ? $this : clone ($this, ['proof' => $proof]);
    }

    public function withInputCut(): self
    {
        return clone ($this, ['input' => ReviewInput::Cut]);
    }

    // The refusal in place of this approval, with a loosening class kept, because what the reviewer did see already weakens the rules, while no other class of a cut change says anything of the part left out.
    public function refusedAsCut(): self
    {
        $refusal = self::cutApproval();

        return ProtectedClass::Loosens === $this->protected ? clone ($refusal, ['protected' => $this->protected, 'protected_reason' => $this->protected_reason]) : $refusal;
    }

    // This verdict with the class another answer gave, because a class belongs to the head it was given on while a vote can be kept on a clean merge of main; none without an answer, which counts as loosening.
    public function withClassOf(?self $answer): self
    {
        return clone ($this, ['protected' => $answer?->protected, 'protected_reason' => $answer?->protected_reason]);
    }

    // For a reviewer that was not shown the whole protected part, because it can see there that the rules are weakened but not that they are not; the missing class then sends the head to the owner.
    public function withoutReassuringClass(): self
    {
        return in_array($this->protected, [ProtectedClass::Tightens, ProtectedClass::Neutral], true) ? clone ($this, ['protected' => null, 'protected_reason' => null]) : $this;
    }

    // An approval without a proof is refused, and so is a changes of P3s only, because the quorum may count either as approval and neither may count unread; a dissent with a P1 or P2 is kept, because without a proof it still asks for changes and only cannot stand in for an approval.
    public function countedAsRead(?ApprovalProof $proof, self $refusal): self
    {
        if ($proof instanceof ApprovalProof) {
            return $this->provedBy($proof);
        }

        return $this->mayCountAsApproval() ? $refusal : $this;
    }

    // A changes verdict with findings, which a round may count as approval (a split vote from the second reviewed head, docs/design/05-architecture/07-reviews.md#review-convergence, or findings about an unchanged line the verdict step sets aside), so it must meet an approval's guards to carry a proof. Like mayCountAsApproval(), only on a fresh verdict.
    #[Ignore]
    public function needsReadProof(): bool
    {
        $recorded = $this->asRecorded();

        return Decision::Changes === $recorded->verdict
            && [] !== $recorded->findings
            && !$recorded->isFailedReview();
    }

    // Null for a verdict no proof counted (an approval of a reviewer that reads the checkout through its own tools, or no approval at all); like isIntakts(), only on a fresh verdict, because a stored one reads back without it.
    #[Ignore]
    public function proof(): ?ApprovalProof
    {
        return $this->proof;
    }

    // By the finding ids the failure verdicts carry, because stored verdicts hold no origin; a reviewer's answer naming one never gets here, since the reviewer refuses it (claimedFailureIds()).
    #[Ignore]
    public function isFailedReview(): bool
    {
        return array_any($this->findings, static fn (Finding $finding): bool => in_array($finding->id, self::FAILED_REVIEWS, true));
    }

    // Only a reviewer's answer can claim one, because Intakt's failure verdicts carry these ids by right and a claimed one would make a counted vote whose findings the ledger drops.
    #[Ignore]
    public function claimedFailureIds(): FindingIds
    {
        if (VerdictOrigin::Intakt === $this->origin) {
            return new FindingIds();
        }

        $ids = array_map(static fn (Finding $finding): string => $finding->id, $this->findings);

        return new FindingIds(...array_unique(array_intersect($ids, self::FAILED_REVIEWS)));
    }

    // A reviewer's own blocked that names findings asks for changes, because every view and the quorum read the stored decision; Intakt's failure verdicts stay blocked. Apply it only to a fresh verdict, never to a stored one, because a stored verdict reads back with origin Reviewer and a stored failure verdict would turn into changes.
    public function asRecorded(): self
    {
        if (Decision::Blocked !== $this->verdict || [] === $this->findings || VerdictOrigin::Intakt === $this->origin) {
            return $this;
        }

        return clone ($this, ['verdict' => Decision::Changes]);
    }

    // Only on a fresh verdict, because a stored one reads back with origin Reviewer.
    #[Ignore]
    public function isIntakts(): bool
    {
        return VerdictOrigin::Intakt === $this->origin;
    }

    // The first finding of a blocked verdict says why, because a recorded blocked verdict is one Intakt gave, and each of those holds its reason in its one finding.
    #[Ignore]
    public function blockedReason(): ?string
    {
        return Decision::Blocked === $this->verdict ? array_first($this->findings)?->text : null;
    }

    // The id alone proves no stop, so a caller that answers a stop request also checks the ledger for one.
    #[Ignore]
    public function isStopped(): bool
    {
        return Decision::Blocked === $this->verdict && array_any($this->findings, static fn (Finding $finding): bool => self::REVIEWER_STOPPED === $finding->id);
    }

    // Only Intakt's own verdict, because a reviewer's answer naming the id must not pass for an agent that gave no result; like isIntakts(), only on a fresh verdict.
    #[Ignore]
    public function isCutBeforeItsResult(): bool
    {
        return $this->isIntakts() && array_any($this->findings, static fn (Finding $finding): bool => self::INCOMPLETE_STREAM === $finding->id);
    }

    // An approval, or a changes verdict whose findings are each a P3 or a claim that a name, file or test is missing, which the quorum counts as approval when the judge defers or rejects every P3 and the head holds every such target; the guards that refuse an approval refuse both, because the judge's marks and the declaration check come only after them. It reads the verdict as recorded, because a reviewer's blocked with findings is recorded as changes after the guards ran; like asRecorded(), only on a fresh verdict, because the guards check a reviewer's answer before it is stored.
    #[Ignore]
    public function mayCountAsApproval(): bool
    {
        $recorded = $this->asRecorded();

        return Decision::Approve === $recorded->verdict
            || (Decision::Changes === $recorded->verdict && [] !== $recorded->findings && !$recorded->isFailedReview() && array_all($recorded->findings, static fn (Finding $finding): bool => Severity::P3 === $finding->severity || $finding->search_target instanceof SearchTarget));
    }

    // A verdict that withholds approval names at least one finding, so a changes or blocked verdict that names none is not a valid verdict.
    #[Ignore]
    public function withholdsApprovalWithoutFinding(): bool
    {
        return Decision::Approve !== $this->verdict && [] === $this->findings;
    }

    public static function incompleteStream(string $reason, Evidence $evidence): self
    {
        $finding = new Finding(
            id: self::INCOMPLETE_STREAM,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer stream ended before its verdict, so the review is blocked: '.$reason,
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'A verdict counts only when the reviewer finished it; a cut-off stream blocks and never counts as approval or changes.',
            evidence: $evidence,
            title: 'The reviewer stream ended early',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    public static function unreadApproval(): self
    {
        $finding = new Finding(
            id: self::UNREAD_APPROVAL,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer approved, or asked only for P3 changes, which can count as approval, without reading the change through the review tools, so the approval is refused and the review is blocked.',
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'An approval counts only from a reviewer that read the change through the review tools.',
            evidence: null,
            title: 'Approval without reading the change',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    // The unread approval of a review job whose CLI has no tool that reads a file, under the same id so it counts and shows as one, with the reason its own proof failed.
    public static function uncitedApproval(): self
    {
        $finding = new Finding(
            id: self::UNREAD_APPROVAL,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer approved, or asked only for P3 changes, which can count as approval, but cited no line the change adds or removes: its review job has no tool that reads a file, so only a cited changed line of the diff it was given shows that it read the change, and the approval is refused and the review is blocked.',
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'An approval from a reviewer without a file tool counts only when it cites a line the change adds or removes.',
            evidence: null,
            title: 'Approval without a cited line',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    public static function cutApproval(): self
    {
        $finding = new Finding(
            id: self::CUT_APPROVAL,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer approved, or asked only for P3 changes, which can count as approval, on a change whose task, diff or a tool answer Intakt cut to its size limit, and nothing shows that it read the part left out, so the approval is refused and the review is blocked.',
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'An approval counts only from a reviewer that was shown the whole change.',
            evidence: null,
            title: 'Approval of a cut change',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    public static function noTools(): self
    {
        $finding = new Finding(
            id: self::NO_TOOLS,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer had no tools to read the change (the review server could not be reached, listed none or was lost during the review), so it did not review and the review is blocked.',
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'A reviewer judges only a change it can read.',
            evidence: null,
            title: 'The reviewer had no tools',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    public static function reviewerStopped(): self
    {
        $finding = new Finding(
            id: self::REVIEWER_STOPPED,
            severity: Severity::P1,
            file: null,
            line: null,
            symbol: null,
            text: 'The reviewer was stopped from the dashboard before it gave its verdict, so it did not finish its review and the review is blocked.',
            fixable_by: FixableBy::Owner,
            repeat: false,
            requirement: 'A stopped reviewer gives no verdict; its review counts as blocked, never as approval or changes.',
            evidence: null,
            title: 'The reviewer was stopped',
            kind: FindingKind::Other,
        );

        return self::raisedByIntakt($finding);
    }

    private static function raisedByIntakt(Finding $finding): self
    {
        return new self(Decision::Blocked, [$finding], [], [], VerdictOrigin::Intakt);
    }
}
