<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Domain\Board;
use Intakt\Core\Dashboard\Domain\BuildTask;
use Intakt\Core\Dashboard\Domain\CheckDurations;
use Intakt\Core\Dashboard\Domain\MeanwhileLine;
use Intakt\Core\Dashboard\Domain\Review;
use Intakt\Core\Dashboard\Domain\ReviewedRound;
use Intakt\Core\Dashboard\Domain\ReviewerOutcome;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\CountedQuotes;
use Intakt\Core\Review\Contract\FailureInWords;
use Intakt\Core\Review\Contract\LatestRoundStatus;
use Intakt\Core\Review\Contract\ReviewerStarted;
use Intakt\Core\Review\Contract\RoundCosts;
use Intakt\Core\Review\Contract\RoundEndings;
use Symfony\Component\Clock\ClockInterface;

final readonly class LedgerReviewPages
{
    // The kinds the board's check times come from, kept in one list so the page's read, the push's read and the watcher's push trigger never miss one another's kind.
    public const array CHECK_DURATIONS = [...LedgerMainChecks::KINDS, ...LedgerPullRequestChecks::KINDS];

    public function __construct(
        private ClockInterface $clock,
        private Ledger $ledger,
        private RoundPayloads $payloads,
        private RoundCosts $costs,
        private ChangeDecision $decision,
        private FailureInWords $failures,
        private RoundEndings $endings,
        private ReplayMarks $marks,
        private LedgerBuildSteps $buildSteps = new LedgerBuildSteps(),
        private CountedQuotes $quotes = new CountedQuotes(),
        private ?LatestRoundStatus $statuses = null,
        private LedgerMainChecks $mainChecks = new LedgerMainChecks(),
        private LedgerPullRequestChecks $pullRequestChecks = new LedgerPullRequestChecks(),
    ) {
    }

    // Null for a round the ledger never started readably, so the page answers 404 instead of an empty review. Read from the starts, then the rows that name the review's rounds, then those that name their calls, because a settled call's row names only its call; never the whole ledger, because each judged state's live update reads it too.
    public function reviewOf(string $round): ?Review
    {
        $rounds = $this->rounds($this->ledger->readOfKind(LedgerEventKind::ReviewStarted));
        $members = $rounds->roundsOfTheReviewOf($round);

        if ([] === $members) {
            return null;
        }

        $added = $this->addUnseen($rounds, $this->ledger->readMentioning(new Mentions(...$members)), []);
        $this->addUnseen($rounds, $this->ledger->readMentioning(new Mentions(...$rounds->callsOf($members))), $added);

        return $rounds->reviewOf($round);
    }

    // Null on a fresh install; read from the starts alone, so a live update can learn whether a round is the install's first before it builds and prices that review.
    public function firstRound(): ?string
    {
        return $this->rounds($this->ledger->readOfKind(LedgerEventKind::ReviewStarted))->firstRound();
    }

    // Read from the starts alone, because the project filter on every page needs only each project's name and first round, never a round's outcome or diff (#5267).
    /**
     * @return list<ReviewedRound>
     */
    public function firstRoundOfEachProject(): array
    {
        return $this->rounds($this->ledger->readOfKind(LedgerEventKind::ReviewStarted))->firstOfEachProject();
    }

    // Null on a fresh install, because then no review has run.
    public function firstReview(): ?Review
    {
        return array_first($this->rounds($this->ledger->readInOrder())->reviews());
    }

    // The review whose first round started last, because a project may hold the reviews of more than one change. Read from the starts that mention the project, then the rows that name that one review's rounds, never the whole ledger and never another review's rounds, because the demo tour asks on every dashboard page (#5329).
    public function latestReviewOf(string $project): ?Review
    {
        $rounds = $this->rounds($this->ledger->readOfKindsMentioning(new Mentions(json_encode($project, JSON_THROW_ON_ERROR)), LedgerEventKind::ReviewStarted));
        $members = $rounds->roundsOfTheLatestReviewOf($project);

        if ([] === $members) {
            return null;
        }

        $this->addUnseen($rounds, $this->ledger->readMentioning(new Mentions(...$members)), []);

        return $rounds->reviewOf($members[0]);
    }

    /**
     * @return list<ReviewedRound>
     */
    public function listedRoundsInStartOrder(): array
    {
        $events = $this->ledger->readOfKinds(LedgerEventKind::ReviewStarted, LedgerEventKind::JudgeDone, LedgerEventKind::ReviewerFindingsRecorded, ...RoundPayloads::REVIEWER_ROWS);

        return $this->rounds($events)->listedInStartOrder();
    }

    // Complete with each round's cost and replay mark, which the list leaves out, because the trends count them; one read serves the figures and the board's cards alike.
    /**
     * @return list<Review>
     */
    public function reviewsOf(RecordedEvents $events): array
    {
        return $this->rounds($events)->reviews();
    }

    // The same reviews without the status of a change's latest round, because Trends shows none and looking one up per change is most of what its read costs on a large ledger (#5425); never for a board, which places its cards by that status.
    /**
     * @return list<Review>
     */
    public function reviewsWithoutStatusOf(RecordedEvents $events): array
    {
        return $this->filled($this->newRounds(null), $events)->reviews();
    }

    // Read from the round's own reviewer starts (the subject index), because a live update goes out for each streamed text and must not read the starts of every other round; the latest start wins, as on the page, and null means the reviewer has not started in that round.
    public function startedReviewerOf(string $round, string $reviewer): ?ReviewerOutcome
    {
        return $this->latestStartIn($this->ledger->readOfKindAbout(LedgerEventKind::ReviewerStarted, $round), $round, $reviewer)
            // Only starts stored before the ledger had a subject lack one, so this set stops growing at the upgrade and a reviewer running across it keeps its heading.
            ?? $this->latestStartIn($this->ledger->readOfKindWithoutSubject(LedgerEventKind::ReviewerStarted), $round, $reviewer);
    }

    public function board(): Board
    {
        return $this->boardOf($this->ledger->readInOrder());
    }

    public function boardOf(RecordedEvents $events): Board
    {
        $rounds = $this->filled($this->newRounds($this->statuses?->forBoard($events)), $events);

        return new Board($this->clock->now(), $rounds->reviews(), $this->tasks($events));
    }

    // The status report needs each decision and reviewer, but no findings or pricing, so the caller reads replay marks only for the rounds it lists.
    public function statusBoardOf(RecordedEvents $events): Board
    {
        $rounds = $this->newRounds($this->statuses?->forBoard($events));
        foreach ($events as $row) {
            if (in_array($row->event->kind, [...BoardCardRows::PLACING, ...RoundPayloads::REVIEWER_ROWS], true)) {
                $rounds->add($row);
            }
        }

        return new Board($this->clock->now(), $rounds->withHistory($rounds->cards()), $this->tasks($events));
    }

    // Only active reviews need their reviewer history because the lanes display neither prices nor past decisions.
    public function lanesOf(RecordedEvents $events): Board
    {
        $tasks = $this->tasks($events);
        $read = $this->cardReadWith($events, $tasks, null);
        $running = $read->board()->runningReviews();

        return new Board($this->clock->now(), $read->withReviewers(array_reverse($running)), $tasks);
    }

    // The board's running reviews from the rows that place cards alone and without a status, because a round's progress publishes these lines and may wait on them before a reviewer's call (#5451); the lines and never the board, because a board read this way would answer for a column, cost or replay mark it never read.
    /**
     * @return list<MeanwhileLine>
     */
    public function meanwhileLines(): array
    {
        $rounds = $this->newRounds(null);
        new BoardCardRows($rounds, $this->ledger)->place($this->ledger->readOfKinds(...BoardCardRows::PLACING));

        return array_map(MeanwhileLine::ofReview(...), new Board($this->clock->now(), $rounds->cards())->runningReviews());
    }

    // From the rows that place cards, the build's steps and the check durations alone, one read by kind, because the reviewer and usage rows are most of a busy ledger and only the cards shown need them (#4859).
    public function cardRead(): BoardCardRead
    {
        return $this->cardReadOf($this->ledger->readOfKinds(LedgerEventKind::BuildStepEnded, ...BoardCardRows::PLACING, ...self::CHECK_DURATIONS));
    }

    // The same cards, columns and counts as boardOf(), read without findings, reporters or tokens, because a card shows none of them and its review page reads them when the card is opened. Placed from the given rows first and completed after, so the counts see every card while only the cards the board page or its push shows read their reviewers and calls and are priced and marked (#4858, #4859).
    public function cardReadOf(RecordedEvents $events): BoardCardRead
    {
        return $this->cardReadWith($events, $this->tasks($events), $this->statuses);
    }

    // The same cards placed from the moment's rows, with the build tasks read beside them from the kept state, so the board page replays no build step (#5085).
    public function cardReadAt(BoardLedgerMoment $moment): BoardCardRead
    {
        return $this->cardReadWith($moment->events, $moment->tasks, $this->statuses?->forBoard($moment->events));
    }

    /**
     * @param list<BuildTask> $tasks
     */
    private function cardReadWith(RecordedEvents $events, array $tasks, ?LatestRoundStatus $statuses): BoardCardRead
    {
        $rounds = $this->newRounds($statuses);
        $rows = new BoardCardRows($rounds, $this->ledger);
        $rows->place($events);

        return new BoardCardRead($rounds, $rows, $this->clock->now(), $rounds->cards(), $tasks, $this->checkDurationsIn($events));
    }

    private function latestStartIn(RecordedEvents $starts, string $round, string $reviewer): ?ReviewerOutcome
    {
        $started = null;

        foreach ($starts as $recorded) {
            $row = $this->payloads->reviewerRowOf($recorded);

            if ($row instanceof ReviewerStarted && $row->round === $round && $row->reviewer === $reviewer) {
                $started = new ReviewerOutcome($row->reviewer, $row->role, $row->tier->value, $recorded->recordedAt)->restarted($recorded->recordedAt, $row->model);
            }
        }

        return $started;
    }

    /**
     * @return list<BuildTask>
     */
    private function tasks(RecordedEvents $events): array
    {
        return array_map(BuildTaskOfStep::of(...), $this->buildSteps->in($events));
    }

    private function rounds(RecordedEvents $events): LedgerRounds
    {
        return $this->filled($this->newRounds($this->statuses), $events);
    }

    private function newRounds(?LatestRoundStatus $statuses): LedgerRounds
    {
        return new LedgerRounds($this->payloads, $this->costs, $this->decision, $this->failures, $this->endings, $this->marks, $this->quotes, $statuses);
    }

    private function filled(LedgerRounds $rounds, RecordedEvents $events): LedgerRounds
    {
        foreach ($events as $recorded) {
            $rounds->add($recorded);
        }

        return $rounds;
    }

    private function checkDurationsIn(RecordedEvents $events): CheckDurations
    {
        return new CheckDurations($this->mainChecks->in($events), $this->pullRequestChecks->in($events));
    }

    // A row both reads find is added once, because a call's tokens and a reviewer's moves count each time they are added; a start found again changes nothing, because the first one counts.
    /**
     * @param array<string, true> $seen
     *
     * @return array<string, true>
     */
    private function addUnseen(LedgerRounds $rounds, RecordedEvents $events, array $seen): array
    {
        foreach ($events as $recorded) {
            $id = $recorded->id->toRfc4122();

            if (!isset($seen[$id])) {
                $rounds->add($recorded);
                $seen[$id] = true;
            }
        }

        return $seen;
    }
}
