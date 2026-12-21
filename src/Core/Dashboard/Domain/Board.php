<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use DateTimeImmutable;

final readonly class Board
{
    // Twelve, because DESIGN.md's crowded column shows 12 cards before "Show n more".
    public const int PAGE_LIMIT = 12;

    // The columns a round moves between, kept in one place because the stream template renders them and LiveBoardHeadline prices their cards.
    public const array PUSHED_COLUMNS = [BoardColumn::WaitingOnYou, BoardColumn::InReview, BoardColumn::Done];

    /** @var list<Review> */
    private array $cards;

    // Built once from the time the board was read, because the live board compares serialized boards and a kept time would make every push differ.
    private WhoIsWorking $working;

    // The build's tasks come apart from the cards, because a task has no card until the build lane lands, yet it ends the first day (#1792, D5) and keeps its project awake while in flight (docs/design/05-architecture/08-merge.md, Adaptive intervals).
    /**
     * @param list<Review>    $reviews
     * @param list<BuildTask> $tasks
     */
    public function __construct(DateTimeImmutable $now, array $reviews, private array $tasks = [], private CheckDurations $checkDurations = new CheckDurations())
    {
        usort($reviews, static fn (Review $one, Review $other): int => $other->latest()->startedAt <=> $one->latest()->startedAt);
        $this->cards = $reviews;
        $this->working = new WhoIsWorking($now, $this->cards, count($this->tasksInFlight()));
    }

    public function hasNoReview(): bool
    {
        return [] === $this->cards;
    }

    /**
     * @return list<Review>
     */
    public function cardsIn(BoardColumn $column): array
    {
        return array_values(array_filter($this->cards, static fn (Review $card): bool => $card->column() === $column));
    }

    // Bounded by the projects, not by the install's history: the first page across every project, each project's own first page, and the requested later page of the named project, or of every project when none is named, so a quiet project keeps its cards beside a busy one and its Show more reads on (#4874, #4875).
    public function pageOf(BoardColumn $column, ?string $project = null, int $page = 1): BoardColumnPage
    {
        $cards = $this->cardsIn($column);
        $byProject = $this->byProject($cards);
        $firstPages = array_map(static fn (array $own): array => array_slice($own, 0, self::PAGE_LIMIT), ['' => $cards] + $byProject);
        $requested = $this->requestedPage(null === $project ? $cards : $byProject[$project] ?? [], $page);
        // The requested page comes beside its scope's first page, under a scope of its own, so choosing another project and back shows that first page again (#4875).
        $shownPages = [] === $requested ? $firstPages : $firstPages + [BoardColumnPage::pageScope($project ?? '', $page) => $requested];

        return new BoardColumnPage(
            $this->inBoardOrder($cards, [...array_merge([], ...array_values($firstPages)), ...$requested]),
            count($cards),
            array_map(count(...), $byProject),
            $this->scopesOfCards($shownPages),
            $project ?? '',
            [] === $requested ? 1 : $page,
        );
    }

    // Every card a push shows with its cost and mark, the first pages the stream renders for each pushed column, so the push prices and marks no other card (#4858).
    /**
     * @return list<Review>
     */
    public function pushedCards(): array
    {
        return array_merge([], ...array_map(fn (BoardColumn $column): array => $this->pageOf($column)->cards, self::PUSHED_COLUMNS));
    }

    // Longest running first, because that is the order of "Meanwhile" in docs/design/mocks/waiting.html.
    /**
     * @return list<Review>
     */
    public function runningReviews(): array
    {
        return array_reverse(array_values(array_filter($this->cards, static fn (Review $card): bool => $card->activeRound() instanceof ReviewedRound)));
    }

    // From the cards in their order, so the newest review's reviewers come first, with the builds in flight the headline counts.
    public function whoIsWorking(): WhoIsWorking
    {
        return $this->working;
    }

    // Kept on the board, so the pushed status line carries them and a push differs from the last one when a check is measured.
    public function checkDurations(): CheckDurations
    {
        return $this->checkDurations;
    }

    // From the cards in their order, so the Trends page lists the same rounds the board shows in review; the queued rounds come apart, because a round no worker started has no card yet.
    /**
     * @param list<QueuedRound> $queued
     */
    public function upNext(array $queued): UpNext
    {
        return new UpNext($this->cards, $queued);
    }

    // From the same open rounds Working now shows, so the line never tells a different story than the cards below it.
    public function headline(): Headline
    {
        return new Headline($this->whoIsWorking(), count($this->cards) + count($this->tasks), count($this->tasksInFlight()));
    }

    // The first day is an install with no tasks and no reviews (#1792, D5), so a task the build has recorded ends it, in flight or at rest, before any review has run.
    public function isFirstDay(): bool
    {
        return [] === $this->cards && [] === $this->tasks;
    }

    // One home for the choice, because the page and the pushed board both show it. Idle is "no build or review job running" (docs/design/05-architecture/08-merge.md, Adaptive intervals): no task in flight and every card Done, since no column holds ready tasks yet (#2732).
    public function mascot(): ?MascotPose
    {
        return match (true) {
            $this->isFirstDay() => MascotPose::Waiting,
            [] === $this->tasksInFlight() && $this->everyColumnButDoneIsEmpty() => MascotPose::Asleep,
            default => null,
        };
    }

    // The projects at rest while another works, so the project filter can show the asleep octopus for one of them: every card Done and no task in flight (#2732).
    /**
     * @return list<string>
     */
    public function idleProjects(): array
    {
        $busy = [
            ...array_map(static fn (BuildTask $task): string => $task->project, $this->tasksInFlight()),
            ...array_map(static fn (Review $card): string => $card->project, array_filter($this->cards, static fn (Review $card): bool => BoardColumn::Done !== $card->column())),
        ];
        $projects = [
            ...array_map(static fn (Review $card): string => $card->project, $this->cards),
            ...array_map(static fn (BuildTask $task): string => $task->project, $this->tasks),
        ];

        return array_values(array_diff(array_unique($projects), $busy));
    }

    // From the counts over every project, so the project filter never hides or shows a column.
    /**
     * @return list<BoardColumn>
     */
    public function shownColumns(): array
    {
        return $this->splitColumns()['shown'];
    }

    /**
     * @return list<BoardColumn>
     */
    public function comingNext(): array
    {
        return $this->splitColumns()['folded'];
    }

    // The newest card while the board is at rest (every card Done, no task in flight), so a quiet phone home can open it instead of an empty Waiting on you (#3142).
    public function newestReviewAtRest(): ?Review
    {
        return [] !== $this->cards && MascotPose::Asleep === $this->mascot() ? $this->cards[0] : null;
    }

    // Null while the column holds a card, because only an empty column says what lands there and when (#2731).
    public function emptyLineOf(BoardColumn $column): ?string
    {
        return [] === $this->cardsIn($column) ? $column->emptyLine() : null;
    }

    // The build's tasks first, then the reviews with a round still running, so the cards read in the path's order (UX2 home, #3326). A judged change is Done and a round that ended without a judge's call has nobody running, so neither is shown as in progress.
    /**
     * @return list<WorkingCard>
     */
    public function workingNow(): array
    {
        return [
            ...array_map(WorkingCard::ofTask(...), $this->tasksInFlight()),
            ...array_map(WorkingCard::ofReview(...), array_values(array_filter($this->cardsIn(BoardColumn::InReview), static fn (Review $review): bool => $review->activeRound() instanceof ReviewedRound))),
        ];
    }

    // Null while a card works, because Working now then shows the cards instead; the words are the first day's, so the board keeps one wording for this line (#2731). Its own line, not the Status page's, because Working now lists changes and the Status page lists reviewers (#3386).
    public function nobodyWorkingNowLine(): ?string
    {
        return [] === $this->workingNow() ? 'Nobody is working yet: reviewers appear here while they review a change' : null;
    }

    // Null while a reviewer runs, because the Status page then lists the reviewers instead.
    public function nobodyWorkingLine(): ?string
    {
        return [] === $this->whoIsWorking()->lanes() ? 'No reviewer is working right now: reviewers appear here while they review a change' : null;
    }

    // Done opens while every other column is empty, so a finished review is seen on arrival instead of behind its strip.
    public function startsCollapsed(BoardColumn $column): bool
    {
        if (BoardColumn::Done === $column && $this->everyColumnButDoneIsEmpty()) {
            return false;
        }

        return $column->startsCollapsed();
    }

    // Done is the last column and can lie past the edge of a narrow board, so opening it alone is not enough to show the finished review on arrival.
    public function startsScrolledToDone(): bool
    {
        return $this->everyColumnButDoneIsEmpty() && 0 < $this->countOf(BoardColumn::Done);
    }

    // Every card of every project, so the page limit on the cards shown never lowers the count.
    public function countOf(BoardColumn $column): int
    {
        return count($this->cardsIn($column));
    }

    /**
     * @param list<Review> $cards
     *
     * @return array<array-key, non-empty-list<Review>>
     */
    private function byProject(array $cards): array
    {
        $byProject = [];

        foreach ($cards as $card) {
            $byProject[$card->project][] = $card;
        }

        return $byProject;
    }

    // A page past the end is empty, checked before the offset is multiplied so a huge page number cannot overflow it.
    /**
     * @param list<Review> $own
     *
     * @return list<Review>
     */
    private function requestedPage(array $own, int $page): array
    {
        if ($page < 2 || $page - 1 > intdiv(count($own), self::PAGE_LIMIT)) {
            return [];
        }

        return array_slice($own, ($page - 1) * self::PAGE_LIMIT, self::PAGE_LIMIT);
    }

    // Each card once and in the column's own order, because a card on the first page across every project is often also on its project's first page.
    /**
     * @param list<Review> $cards
     * @param list<Review> $selected
     *
     * @return list<Review>
     */
    private function inBoardOrder(array $cards, array $selected): array
    {
        $kept = array_flip(array_map(spl_object_id(...), $selected));

        return array_values(array_filter($cards, static fn (Review $card): bool => isset($kept[spl_object_id($card)])));
    }

    // A scope is a project, or '' for every project like the project filter's All projects, because no project name is empty; the browser shows the page of the scope the filter holds (assets/column-more.js).
    /**
     * @param array<array-key, list<Review>> $shownPages
     *
     * @return array<int, non-empty-list<string>>
     */
    private function scopesOfCards(array $shownPages): array
    {
        $scopes = [];

        foreach ($shownPages as $scope => $cards) {
            foreach ($cards as $card) {
                $scopes[spl_object_id($card)][] = (string) $scope;
            }
        }

        return $scopes;
    }

    /**
     * @return list<BuildTask>
     */
    private function tasksInFlight(): array
    {
        return array_values(array_filter($this->tasks, static fn (BuildTask $task): bool => $task->inFlight));
    }

    // One pass for both lists, because a column the board shows must never also be named in the Coming next line.
    /**
     * @return array{shown: list<BoardColumn>, folded: list<BoardColumn>}
     */
    private function splitColumns(): array
    {
        $split = ['shown' => [], 'folded' => []];
        foreach (BoardColumn::cases() as $column) {
            $split[$column->foldsIntoComingNext($this->countOf($column)) ? 'folded' : 'shown'][] = $column;
        }

        return $split;
    }

    private function everyColumnButDoneIsEmpty(): bool
    {
        return array_all(BoardColumn::cases(), fn (BoardColumn $column): bool => BoardColumn::Done === $column || 0 === $this->countOf($column));
    }
}
