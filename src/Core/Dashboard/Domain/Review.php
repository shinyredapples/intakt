<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Domain;

use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Review\Contract\ReviewStatus;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;

final readonly class Review
{
    public string $project;
    public string $change;

    /**
     * @param non-empty-list<ReviewedRound> $rounds
     */
    public function __construct(public array $rounds, private Timeline $timeline = Timeline::Current, private ?ReviewStatus $status = null, private ChangeState $pullRequest = ChangeState::Open, private ReworkQuestion $question = ReworkQuestion::None)
    {
        $this->project = $rounds[0]->project;
        $this->change = $rounds[0]->change;
    }

    // The timeline, status and close state stay, because a board card is placed before its rounds are priced and marked, and pricing must never move it.
    /**
     * @param non-empty-list<ReviewedRound> $rounds
     */
    public function withRounds(array $rounds): self
    {
        return clone ($this, ['rounds' => $rounds]);
    }

    // Derived from the rounds and never stored, because one live round means some verdict of the change was given on it.
    public function everyRoundIsAReplay(): bool
    {
        return array_all($this->rounds, static fn (ReviewedRound $round): bool => $round->isReplay());
    }

    // Lowest number, then lowest id, and not the first element, because the reader puts the round of the address first among rounds of equal number (older rounds have none), and every page of one review must name the same round.
    public function firstRound(): string
    {
        $ids = array_map(static fn (ReviewedRound $round): string => $round->round, $this->rounds);
        $numbers = array_map(static fn (ReviewedRound $round): int => $round->number ?? 0, $this->rounds);
        array_multisort($numbers, SORT_NUMERIC, $ids, SORT_STRING);

        return $ids[0];
    }

    public function latest(): ReviewedRound
    {
        return array_last($this->rounds);
    }

    // From the status the forge label reads, so the two never disagree; a review without a published verdict (a local branch, a replay, history kept apart) is In review until judged and Done after.
    public function column(): BoardColumn
    {
        // A judged review of a closed or merged pull request waits on nobody, whatever its status says, because no builder, CI run or owner acts on it any more.
        if (ChangeState::Closed === $this->pullRequest && $this->latest()->isChecked()) {
            return BoardColumn::Done;
        }

        // Except a rework's question on the head of an open pull request, first round or re-review alike, because it holds whatever the running round decides, and the label shows it too.
        if (!$this->latest()->isChecked() && ReworkQuestion::Open === $this->question && ReviewStatus::WaitingOnYou === $this->status && ChangeState::Closed !== $this->pullRequest) {
            return BoardColumn::WaitingOnYou;
        }

        // Whatever else the status says, because a round is published only after it is judged, so a status read after the ledger snapshot can belong to a publication the snapshot does not show yet.
        if (!$this->latest()->isChecked()) {
            return BoardColumn::InReview;
        }

        return match ($this->status) {
            ReviewStatus::WithBuilder => BoardColumn::InReview,
            ReviewStatus::WaitingOnYou => BoardColumn::WaitingOnYou,
            ReviewStatus::Approved, ReviewStatus::InReview, null => BoardColumn::Done,
        };
    }

    // Only the latest round counts, because the button starts the round after it on the head the change has now.
    public function source(): ?RoundSource
    {
        return $this->latest()->source;
    }

    // Sent with the button as the page shows it, so a double submit or a page gone stale after another round started is refused instead of opening one more round.
    public function nextNumber(): ?int
    {
        if (Timeline::HistoryOnly === $this->timeline) {
            return null;
        }

        $latest = $this->latest()->number;

        return null === $latest ? null : $latest + 1;
    }

    // Null once the judge has called the latest round or it ended without a call, because nothing is then in progress.
    public function activeRound(): ?ReviewedRound
    {
        $latest = $this->latest();

        return $latest->isChecked() || $latest->hasEnded() ? null : $latest;
    }

    // Null when the round belongs to another review or is not judged yet, so a finding's page never shows a stranger's finding or one without the judge's call.
    public function checkedRound(string $round): ?ReviewedRound
    {
        return array_find($this->rounds, static fn (ReviewedRound $candidate): bool => $candidate->round === $round && $candidate->isChecked());
    }

    // Null before the first judge's call, because only a judged round has findings to carry forward.
    public function lastCheckedRound(): ?ReviewedRound
    {
        $checked = array_filter($this->rounds, static fn (ReviewedRound $round): bool => $round->isChecked());

        return [] === $checked ? null : array_last($checked);
    }

    /**
     * @return list<RoundFinding>
     */
    // A follow-up waits for a later task, so only a "fix now" finding stays open into the next round.
    public function openFindings(): array
    {
        $checked = $this->lastCheckedRound();

        return $checked instanceof ReviewedRound ? $checked->actFindings() : [];
    }

    public function tokens(): TokenFigures
    {
        return array_reduce($this->rounds, static fn (TokenFigures $sum, ReviewedRound $round): TokenFigures => $sum->plus($round->tokens), TokenFigures::none());
    }

    public function cost(): Cost
    {
        return array_reduce($this->rounds, static fn (Cost $sum, ReviewedRound $round): Cost => $sum->plus($round->cost), Cost::none());
    }

    /**
     * @return list<PathStep>
     */
    public function path(): array
    {
        return ReviewPath::of($this);
    }
}
