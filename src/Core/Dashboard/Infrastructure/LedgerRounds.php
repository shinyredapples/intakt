<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Dashboard\Domain\JudgeCall;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Dashboard\Domain\ReviewerProgress;
use Intakt\Core\Dashboard\Domain\RoundFinding;
use Intakt\Core\Dashboard\Domain\Timeline;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\CatchUpOwed;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\CountedQuotes;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReplayMark;
use Intakt\Core\Review\Contract\ReviewerBlocked;
use Intakt\Core\Review\Contract\ReviewerFailed;
use Intakt\Core\Review\Contract\ReviewerFindingsRecorded;
use Intakt\Core\Review\Contract\ReviewerStarted;
use Intakt\Core\Review\Contract\ReviewerStopped;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\RoundCostList;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Core\Review\Contract\RoundEnding;
use Intakt\Core\Review\Contract\RoundEndingLookup;
use Intakt\Core\Review\Contract\RoundEndings;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Collected per round and joined at the end, because a reviewer's, the judge's or a call's event says nothing about where its round's start sits in the ledger; excluded from the container because LedgerReviewPages builds one per read.
#[Exclude]
final class LedgerRounds
{
    private const string UNRECORDED_REASON = 'Reason not recorded: this verdict was written before Intakt kept the reason of a blocked verdict.';

    /** @var array<string, ReviewedRound> */
    private array $started = [];

    /** @var array<string, array<string, ReviewerOutcome>> */
    private array $outcomes = [];

    // Only the judge's marks are read on arrival, with the row kept, because a board card needs the call and its time while only a review page reads the findings the row holds.
    /** @var array<string, array{judge: VerdictStepDone, row: RecordedEvent}> */
    private array $judged = [];

    /** @var array<string, ReplayMark> */
    private array $roundMarks = [];

    // Kept unread until a review page asks, because a board card never shows who reported what.
    /** @var list<RecordedEvent> */
    private array $reporterRows = [];

    /** @var array<string, array<string, list<string>>>|null */
    private ?array $findingsByReviewer = null;

    // Null for a reviewer whose row was written before reporters' severities were recorded, because such a round must be left out of the reviewer chart, never guessed.
    /** @var array<string, array<string, array<string, string>|null>> */
    private array $severitiesByReviewer = [];

    // Taken on the first unjudged round of this read, because a read's rounds all share one look at the failure transport.
    private ?RoundEndingLookup $lookup = null;

    // Kept beside the tokens counted from them, because a round's cost must come from the rows its tokens come from.
    /** @var list<RecordedEvent> */
    private array $usage = [];

    // Counted on first use, because reading every usage row is the largest part of a board's read and no card shows tokens.
    private ?LedgerTokens $tokens = null;

    public function __construct(
        private readonly RoundPayloads $payloads,
        private readonly RoundCosts $costs,
        private readonly ChangeDecision $decision,
        private readonly FailureInWords $failures,
        private readonly RoundEndings $endings,
        private readonly ReplayMarks $marks,
        private readonly CountedQuotes $quotes = new CountedQuotes(),
    ) {
    }

    public function add(RecordedEvent $recorded): void
    {
        $kind = $recorded->event->kind;

        if (LedgerEventKind::UsageRecorded === $kind) {
            $this->addUsage($recorded);

            return;
        }

        if (LedgerEventKind::ReviewStarted === $kind) {
            $this->addStart($recorded);

            return;
        }

        if (LedgerEventKind::JudgeDone === $kind) {
            $this->addJudge($recorded);

            return;
        }

        if (LedgerEventKind::ReviewerFindingsRecorded === $kind) {
            $this->reporterRows[] = $recorded;

            return;
        }

        $this->addReviewerRow($recorded);
    }

    public function reviewOf(string $round): ?Review
    {
        $rounds = $this->membersOf($round);

        return [] === $rounds ? null : $this->reviewOn($rounds, $this->costsOf($rounds));
    }

    // Empty for a round never started readably; known from the starts alone, so a read of one review can learn which rounds to read before it reads them.
    /**
     * @return list<string>
     */
    public function roundsOfTheReviewOf(string $round): array
    {
        return array_map(static fn (ReviewedRound $member): string => $member->round, $this->membersOf($round));
    }

    // The first round of the review read first, as in reviews(), so it names the same round as the first review's first round.
    public function firstRound(): ?string
    {
        $first = array_first($this->started);

        return $first instanceof ReviewedRound ? array_first($this->roundsOfTheReviewOf($first->round)) : null;
    }

    /**
     * @param list<string> $rounds
     *
     * @return list<string>
     */
    public function callsOf(array $rounds): array
    {
        return $this->counted()->callsOf($rounds);
    }

    // Complete with findings, reporters and tokens, for the pages that show or count them.
    /**
     * @return list<Review>
     */
    public function reviews(): array
    {
        $grouped = $this->grouped();

        if ([] === $grouped) {
            return [];
        }

        $costs = $this->costsOf(array_merge(...$grouped));

        return array_map(fn (array $rounds): Review => $this->reviewOn($rounds, $costs), $grouped);
    }

    // The same reviews as reviews(), placed, decided, priced and marked the same way, but without findings, dropped findings, reporters or tokens, because a board card shows none of them and reading them is most of the work.
    /**
     * @return list<Review>
     */
    public function cards(): array
    {
        $grouped = $this->grouped();

        if ([] === $grouped) {
            return [];
        }

        $costs = $this->costsOf(array_merge(...$grouped));

        return array_map(fn (array $rounds): Review => $this->cardOn($rounds, $costs), $grouped);
    }

    // In the ledger order of each round's first readable start, because the review list sorts by it and a later start must not move a round; without cost, tokens or replay mark, because the list shows none of them and each costs a query per round.
    /**
     * @return list<ReviewedRound>
     */
    public function listedInStartOrder(): array
    {
        return array_map($this->decidedAsOnThePage(...), array_values($this->started));
    }

    // Each review is read from its first round in ledger order and its rounds are skipped after, so a change with several rounds is one review. The ids come from the rounds, not the keys, because PHP turns a key of digits into an integer.
    /**
     * @return list<non-empty-list<ReviewedRound>>
     */
    private function grouped(): array
    {
        $grouped = [];
        $seen = [];

        foreach ($this->started as $started) {
            $rounds = isset($seen[$started->round]) ? [] : $this->membersOf($started->round);

            if ([] !== $rounds) {
                $grouped[] = $rounds;
                $seen += array_fill_keys(array_map(static fn (ReviewedRound $member): string => $member->round, $rounds), true);
            }
        }

        return $grouped;
    }

    /**
     * @return list<ReviewedRound>
     */
    private function membersOf(string $round): array
    {
        $chosen = $this->started[$round] ?? null;

        if (!$chosen instanceof ReviewedRound) {
            return [];
        }

        $rounds = $this->oneSequenceOf($chosen, $this->sameReviewAs($chosen));
        usort($rounds, static fn (ReviewedRound $one, ReviewedRound $other): int => ($one->number ?? 0) <=> ($other->number ?? 0));

        return $rounds;
    }

    /**
     * @return non-empty-list<ReviewedRound>
     */
    private function sameReviewAs(ReviewedRound $chosen): array
    {
        $others = array_filter($this->started, static fn (ReviewedRound $other): bool => $other !== $chosen && $chosen->isOfTheSameReviewAs($other));

        return [$chosen, ...array_values($others)];
    }

    // A round number twice among the spellings of one pull request means two spellings were stored apart before the migration to the canonical address (Version20261122100000), each with a numbering of its own; only the chosen round's spelling is then its review, because mixing two numberings would make a legacy round the latest and offer a round number storage does not expect.
    /**
     * @param list<ReviewedRound> $rounds
     *
     * @return list<ReviewedRound>
     */
    private function oneSequenceOf(ReviewedRound $chosen, array $rounds): array
    {
        $numbers = array_filter(array_map(static fn (ReviewedRound $round): ?int => $round->number, $rounds), static fn (?int $number): bool => null !== $number);

        if (count($numbers) === count(array_unique($numbers))) {
            return $rounds;
        }

        return array_values(array_filter($rounds, static fn (ReviewedRound $round): bool => $round->change === $chosen->change));
    }

    // Counted at once only after the tokens were first asked for, because a review read adds the rows of its calls after it asked which calls its rounds made.
    private function addUsage(RecordedEvent $recorded): void
    {
        $this->usage[] = $recorded;

        if ($this->tokens instanceof LedgerTokens) {
            $this->countUsage($this->tokens, $recorded);
        }
    }

    private function countUsage(LedgerTokens $tokens, RecordedEvent $recorded): void
    {
        $usage = $this->payloads->usageOf($recorded);

        if (null !== $usage) {
            $tokens->add($usage);
        }
    }

    private function counted(): LedgerTokens
    {
        if ($this->tokens instanceof LedgerTokens) {
            return $this->tokens;
        }

        $tokens = new LedgerTokens();

        foreach ($this->usage as $recorded) {
            $this->countUsage($tokens, $recorded);
        }

        return $this->tokens = $tokens;
    }

    // The first readable start counts, as on the review list, so a repeated start cannot move or change the round.
    private function addStart(RecordedEvent $recorded): void
    {
        $started = $this->payloads->startOf($recorded);

        if ($started instanceof ReviewedRound) {
            $this->started += [$started->round => $started];
        }
    }

    // The Review module records one judge call per round, so a second one could only be a stray row and the first stays.
    private function addJudge(RecordedEvent $recorded): void
    {
        $judge = $this->payloads->judgeOf($recorded);

        if ($judge instanceof VerdictStepDone) {
            $this->judged += [$judge->round => ['judge' => $judge, 'row' => $recorded]];
        }
    }

    /**
     * @param list<VerdictStepDoneFinding> $findings
     *
     * @return list<RoundFinding>
     */
    // A marked id keeps its row without its text, because the judge's call is recorded even where the finding's text is not (rounds judged before it was, or an unreadable entry).
    private function judgedFindings(VerdictStepDone $judge, array $findings): array
    {
        $recorded = array_map(static fn (VerdictStepDoneFinding $finding): RoundFinding => new RoundFinding(
            $finding->id,
            $finding->severity->value,
            $finding->text,
            [...$finding->merged],
            $finding->file,
            $finding->line,
            title: $finding->title,
            kind: $finding->kind,
        ), $findings);

        return array_map(static fn (RoundFinding $finding): RoundFinding => match (true) {
            $judge->act->contains($finding->id) => $finding->calledBy(JudgeCall::Act),
            $judge->followUps->contains($finding->id) => $finding->calledBy(JudgeCall::FollowUp),
            default => $finding,
        }, [...$this->entriesOf($recorded), ...$this->markedOnly($judge, $recorded)]);
    }

    /**
     * @return list<RoundFinding>
     */
    private function droppedFindings(RecordedEvent $recorded): array
    {
        // The quotes come from the quote check itself, never from the card's own reading of the text, so the list is the one the recorded reason counted.
        return array_map(fn (DroppedFinding $finding): RoundFinding => new RoundFinding($finding->id, $finding->severity->value, $finding->text, [], $finding->file, $finding->line, $finding->reason, $this->quotes->of($finding->text), $finding->nearest), $this->payloads->droppedOf($recorded));
    }

    /**
     * @param list<RoundFinding> $recorded
     *
     * @return list<RoundFinding>
     */
    // A finding an act entry stands for gets no row of its own, because the act list names each place once.
    private function entriesOf(array $recorded): array
    {
        $merged = array_merge([], ...array_map(static fn (RoundFinding $finding): array => $finding->merged, $recorded));

        return array_values(array_filter($recorded, static fn (RoundFinding $finding): bool => !in_array($finding->id, $merged, true)));
    }

    /**
     * @param list<RoundFinding> $recorded
     *
     * @return list<RoundFinding>
     */
    private function markedOnly(VerdictStepDone $judge, array $recorded): array
    {
        $recordedIds = array_map(static fn (RoundFinding $finding): string => $finding->id, $recorded);

        return array_map(static fn (string $id): RoundFinding => new RoundFinding($id, null, null), array_values(array_diff(array_unique([...$judge->act, ...$judge->followUps]), $recordedIds)));
    }

    private function addReviewerRow(RecordedEvent $recorded): void
    {
        $row = $this->payloads->reviewerRowOf($recorded);

        if (null !== $row) {
            $outcome = $this->outcomes[$row->round][$row->reviewer] ?? new ReviewerOutcome($row->reviewer, $row->role, $row->tier->value, $recorded->recordedAt);
            $this->outcomes[$row->round][$row->reviewer] = $this->moved($outcome, $row, $recorded->recordedAt);
        }
    }

    private function moved(ReviewerOutcome $outcome, ReviewerStarted|VerdictReceived|ReviewerFailed|ReviewerBlocked|ReviewerStopped|CatchUpOwed $row, DateTimeImmutable $at): ReviewerOutcome
    {
        return match (true) {
            $row instanceof ReviewerStarted => $outcome->restarted($at, $row->model),
            $row instanceof VerdictReceived => $outcome->answered($row->decision, $row->findings, $row->mode)->because($row->reason ?? $this->unrecordedReasonOf($row->decision))->provedBy($row->proof),
            $row instanceof ReviewerFailed => $outcome->failed($this->failures->of($row->failure)),
            $row instanceof ReviewerBlocked => $outcome->blocked($row->reason),
            $row instanceof ReviewerStopped => $outcome->stopped(),
            $row instanceof CatchUpOwed => $outcome->substitutedBy($row->substitute->value, $row->model),
        };
    }

    // A blocked verdict recorded before reasons were kept still says so, because Blocked must never show without a word on why.
    private function unrecordedReasonOf(Decision $decision): ?string
    {
        return Decision::Blocked === $decision ? self::UNRECORDED_REASON : null;
    }

    // Priced together, because each pricing goes through every usage row of the read.
    /**
     * @param list<ReviewedRound> $rounds
     */
    private function costsOf(array $rounds): RoundCostList
    {
        return $this->costs->costsIn(new RecordedEvents($this->usage), ...array_map(static fn (ReviewedRound $round): string => $round->round, $rounds));
    }

    /**
     * @param non-empty-list<ReviewedRound> $rounds
     */
    private function reviewOn(array $rounds, RoundCostList $costs): Review
    {
        return new Review(array_map(fn (ReviewedRound $member): ReviewedRound => $this->completed($member, $costs), $rounds), $this->timelineOf($rounds));
    }

    private function completed(ReviewedRound $round, RoundCostList $costs): ReviewedRound
    {
        return $this->decidedAsOnThePage($round->withTokens($this->counted()->ofRound($round->round))->withCost($costs->of($round->round))->markedAs($this->markOf($round)));
    }

    /**
     * @param non-empty-list<ReviewedRound> $rounds
     */
    private function cardOn(array $rounds, RoundCostList $costs): Review
    {
        return new Review(array_map(fn (ReviewedRound $member): ReviewedRound => $this->decidedForTheCard($member->withCost($costs->of($member->round))->markedAs($this->markOf($member))), $rounds), $this->timelineOf($rounds));
    }

    // A spelling other than its canonical form, kept apart from rounds of its pull request, is history only, because storage numbers every new round of that pull request on the canonical row.
    /**
     * @param non-empty-list<ReviewedRound> $members
     */
    private function timelineOf(array $members): Timeline
    {
        $member = $members[0];
        $keptApart = $member->change !== ChangeAddress::canonical($member->change) && count($members) < count($this->sameReviewAs($member));

        return $keptApart ? Timeline::HistoryOnly : Timeline::Current;
    }

    // Each round keeps its own mark, never one of its review, because a replay round opened after a live round of the same change is still a replay; kept per round for one read, because the board and a review page may ask for the same round more than once.
    private function markOf(ReviewedRound $round): ReplayMark
    {
        return $this->roundMarks[$round->round] ??= $this->marks->ofRound($round->round, $round->project);
    }

    // The one place that decides a round's outcomes, findings, ending and state, so the review list and the review page never decide them apart.
    private function decidedAsOnThePage(ReviewedRound $round): ReviewedRound
    {
        $completed = $this->withReporters($this->withOutcomesOf($round));
        $judged = $this->judged[$round->round] ?? null;

        if (null === $judged) {
            return $this->endedOrRunning($completed);
        }

        [$judge, $row] = [$judged['judge'], $judged['row']];
        $completed = match ($judge->fallback) {
            true => $completed->judgedByFallback(),
            false => $completed->judgedOnItsOwnMarks(),
            null => $completed,
        };

        if (!$this->payloads->isEveryJudgedFindingRecorded($row, $judge)) {
            $completed = $completed->withFindingsMissing();
        }

        $findings = $this->payloads->judgedFindingsOf($row);
        $marked = $this->judgedFindings($judge, $findings ?? []);
        $completed = null === $findings ? $completed->judgedFromMarksOnly($marked, $row->recordedAt) : $completed->judgedWith($marked, $row->recordedAt);

        return $this->decided($completed->withDropped($this->droppedFindings($row)), $judge->votes);
    }

    // Judged, ended or running and decided by the same rules as decidedAsOnThePage(), from the judge's marks alone, so a card sits in the column and shows the outcome its review page shows.
    private function decidedForTheCard(ReviewedRound $round): ReviewedRound
    {
        $completed = $this->withOutcomesOf($round);
        $judged = $this->judged[$round->round] ?? null;

        return null === $judged ? $this->endedOrRunning($completed) : $this->decided($completed->judgedWith([], $judged['row']->recordedAt), $judged['judge']->votes);
    }

    private function withOutcomesOf(ReviewedRound $round): ReviewedRound
    {
        return $round->withOutcomes(array_values($this->outcomes[$round->round] ?? []));
    }

    // Left unrecorded unless every reviewer with a verdict has a readable row, because a round completed before the rows were written, or one whose row cannot be read, has no full record, and a partial one would turn a finding two reviewers reported into a one-reviewer catch.
    private function withReporters(ReviewedRound $round): ReviewedRound
    {
        $reported = $this->reportedByReviewer()[$round->round] ?? null;

        if (null === $reported) {
            return $round;
        }

        $answered = array_filter($round->outcomes, static fn (ReviewerOutcome $outcome): bool => ReviewerProgress::Answered === $outcome->progress);
        $unrecorded = array_filter($answered, static fn (ReviewerOutcome $outcome): bool => !array_key_exists($outcome->id, $reported));

        if ([] !== $unrecorded) {
            return $round;
        }

        $severities = $this->severitiesByReviewer[$round->round] ?? [];
        $rated = array_filter($severities, static fn (?array $rated): bool => null !== $rated);

        // A reviewer's row written before severities were recorded leaves out only that reviewer's severities, so the finding page still shows what the others gave.
        return [] === $rated && [] !== $reported ? $round->withFindingsByReviewer($reported) : $round->withFindingsByReviewer($reported)->withSeveritiesByReviewer($rated);
    }

    // Read once, on the first round a review page completes; the latest row of a reviewer in a round wins.
    /**
     * @return array<string, array<string, list<string>>>
     */
    private function reportedByReviewer(): array
    {
        if (null !== $this->findingsByReviewer) {
            return $this->findingsByReviewer;
        }

        $this->findingsByReviewer = [];

        foreach ($this->reporterRows as $recorded) {
            $row = $this->payloads->reviewerFindingsOf($recorded);

            if ($row instanceof ReviewerFindingsRecorded) {
                $this->findingsByReviewer[$row->round][$row->reviewer] = [...$row->findings];
                $this->severitiesByReviewer[$row->round][$row->reviewer] = null === $row->severities ? null : array_map(static fn (Severity $severity): string => $severity->value, $row->severities);
            }
        }

        return $this->findingsByReviewer;
    }

    private function endedOrRunning(ReviewedRound $round): ReviewedRound
    {
        $this->lookup ??= $this->endings->lookup();
        $ending = $this->lookup->ofUnjudged($round->round, $round->reviewers, $round->startedAt);

        return $ending instanceof RoundEnding ? $round->endedAs($ending) : $round;
    }

    // Only a judged round with a recorded quorum gets an outcome, because the console decides once the judge is done and a policy must never be guessed.
    /**
     * @param array<string, Decision> $counted
     */
    private function decided(ReviewedRound $round, array $counted): ReviewedRound
    {
        if (!$round->quorum instanceof QuorumPolicy) {
            return $round;
        }

        $votes = array_map(static fn (ReviewerOutcome $outcome): PanelVerdict => new PanelVerdict(Tier::from($outcome->tier), new Verdict(self::voteOf($outcome, $counted), [], [], []), ReviewLane::ofRole($outcome->role)), $round->outcomes);
        $unstarted = array_fill(0, max(0, $round->reviewers - count($votes)), new PanelVerdict(Tier::Standard, new Verdict(Decision::Blocked, [], [], [])));

        return $round->decidedAs($this->decision->of($round->quorum, [...$votes, ...$unstarted]));
    }

    // A reviewer without a verdict votes as blocked, as in the Review module, so a failed or unstarted reviewer never helps a quorum; an answer counts as the judge step recorded it, as the console counts it.
    /**
     * @param array<string, Decision> $counted
     */
    private static function voteOf(ReviewerOutcome $outcome, array $counted): Decision
    {
        if (ReviewerProgress::Answered !== $outcome->progress) {
            return Decision::Blocked;
        }

        return $counted[$outcome->id] ?? $outcome->decision ?? Decision::Blocked;
    }
}
