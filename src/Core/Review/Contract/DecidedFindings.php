<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Matched by id because the verdict step's answer is data, and prose of a finding is never read; a gate-gap P3 is never on the act list, because a gate that misses a case gets a gate issue and not a send-back (decision D4 of #845): marked act or defer it is a follow-up, marked reject it is rejected, and without a mark it is on neither list, because only the verdict step's own mark may set a finding aside. Every P1 or P2 about a changed line is always on the act list whatever its mark, a gate gap too, because the gate-gap flag is the reviewer's own unverified claim and must never take away the veto of a blocking finding nor let the fallback's act make a follow-up (a defer or reject keeps only the verdict step's note, as given, because the ledger redacts it when it stores it), and any other P3 with no mark or marked reject is on neither list. One about an unchanged line is judged by its mark, because an old defect must not block the change, and it leaves the act list only by an explicit defer or reject, so a missing mark never drops it.
#[Exclude]
final readonly class DecidedFindings
{
    /**
     * @param list<Finding>        $findings
     * @param list<Finding>        $actList
     * @param list<FollowUp>       $followUps
     * @param list<DroppedFinding> $dropped
     * @param list<Finding>        $rejected
     */
    private function __construct(
        public array $findings,
        public array $actList,
        public array $followUps,
        public array $dropped,
        public SameCause $sameCause,
        // The P3 findings and the ones about an unchanged line that the verdict step marked reject, apart from the ones it gave no mark, because only the verdict step's own mark lets a changes verdict count as approval.
        public array $rejected,
        public VerdictStepNotes $notes,
        // True when the fallback for an answer that cannot be read stands in for the verdict step, taken from the verdict step call that chose it, because the marks cannot tell: a fallback over P1 and P2 findings alone marks every one.
        public bool $fallback,
        public VerdictPath $path,
    ) {
    }

    /**
     * @param list<Finding>        $findings
     * @param list<DroppedFinding> $dropped
     */
    public static function of(VerdictStepCall $call, array $findings, array $dropped = []): self
    {
        $marks = [];
        $sameCause = new SameCause();
        $given = array_map(static fn (Finding $finding): string => $finding->id, $findings);

        foreach ($call->marks as $decided) {
            $marks[$decided->id] = $decided->mark;
            if (null !== $decided->same_cause_as && $decided->same_cause_as !== $decided->id && in_array($decided->id, $given, true) && in_array($decided->same_cause_as, $given, true)) {
                $sameCause = $sameCause->with($decided->id, $decided->same_cause_as);
            }
        }

        $actList = array_values(array_filter($findings, static fn (Finding $finding): bool => self::actedOn($finding, $marks[$finding->id] ?? null, $call)));
        $deferred = array_values(array_filter($findings, static fn (Finding $finding): bool => self::deferred($finding, $marks[$finding->id] ?? null, $call)));
        $rejected = array_values(array_filter($findings, static fn (Finding $finding): bool => self::rejected($finding, $marks[$finding->id] ?? null, $call)));

        return new self($findings, $actList, array_map(static fn (Finding $finding): FollowUp => new FollowUp($finding), $deferred), $dropped, $sameCause, $rejected, self::notesOf($call, $findings), $call->fallback(), $call->path());
    }

    private static function actedOn(Finding $finding, ?Mark $mark, VerdictStepCall $call): bool
    {
        if (self::blocking($finding)) {
            return !$call->isAboutUnchangedLine($finding->id) || !in_array($mark, [Mark::Defer, Mark::Reject], true);
        }

        return !self::neverActedOn($finding) && Mark::Act === $mark;
    }

    // A gate-gap P3 or an owner's proposal the verdict step marked act is deferred as well, because a gate that misses a case gets a gate issue and a proposal waits for the owner, not a send-back.
    private static function deferred(Finding $finding, ?Mark $mark, VerdictStepCall $call): bool
    {
        if (self::blocking($finding)) {
            return $call->isAboutUnchangedLine($finding->id) && Mark::Defer === $mark;
        }

        return self::neverActedOn($finding) ? in_array($mark, [Mark::Act, Mark::Defer], true) : Mark::Defer === $mark;
    }

    private static function rejected(Finding $finding, ?Mark $mark, VerdictStepCall $call): bool
    {
        return Mark::Reject === $mark && (!self::blocking($finding) || $call->isAboutUnchangedLine($finding->id));
    }

    // Only a P1 or P2 marked defer or reject keeps a note, because for a changed line plain code does not apply that mark (the finding stays on the act list), so the note takes the place of the mark, and for an unchanged line it says why the finding was set aside.
    /**
     * @param list<Finding> $findings
     */
    private static function notesOf(VerdictStepCall $call, array $findings): VerdictStepNotes
    {
        $blocking = array_map(static fn (Finding $finding): string => $finding->id, array_filter($findings, self::blocking(...)));
        $notes = new VerdictStepNotes();

        foreach ($call->marks as $decided) {
            if (null !== $decided->note && Mark::Act !== $decided->mark && in_array($decided->id, $blocking, true)) {
                $notes = $notes->with($decided->id, $decided->note);
            }
        }

        return $notes;
    }

    private static function blocking(Finding $finding): bool
    {
        return Severity::P3 !== $finding->severity;
    }

    private static function neverActedOn(Finding $finding): bool
    {
        return $finding->gate_gap || $finding->proposesToOwner();
    }
}
