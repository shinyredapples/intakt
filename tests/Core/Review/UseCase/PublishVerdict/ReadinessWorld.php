<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Infrastructure\StoredRoundStalls;
use Intakt\Core\Review\UseCase\PublishVerdict\FinalAskReadiness;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\ReviewChange\UpperWait;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\WatchedHeads;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;

// Answers as the forge does for a head that is ready for the owner by default; a test changes one answer, so each case shows the one condition it misses.
final class ReadinessWorld implements HeadChecks, HeadConflicts, ChangeAuthorship
{
    /** @var list<CiRunState> */
    public array $ci = [CiRunState::Succeeded];

    public ?string $ciHead = null;

    public bool $merges = true;

    public bool $byDependencyBot = false;

    public ForgeReadFailed|ForgeRateLimited|null $mergeUnanswered = null;

    public ?ForgeReadFailed $authorUnanswered = null;

    // Runs during the merge read, so a test can start a review between the two looks at the rounds.
    /** @var ?Closure(): void */
    public ?Closure $duringMergeRead = null;

    /** @var list<string> */
    public array $reads = [];

    public function asks(RoundFixture $fixture, ProtectedHeads $protected, ?Ledger $askLedger = null): OwnerAsks
    {
        $ledger = $fixture->ledger();
        $later = new LaterRounds($fixture->transactions(), $fixture->noFailedJudgings(), new StoredRoundStalls($fixture->entities, $fixture->clock, new UpperWait()), $fixture->verdictsForTheLoop());

        return new OwnerAsks(new HandedOverChanges($ledger), $protected, $this, new WatchedHeads($ledger), new FinalAskReadiness($later, $this, $this, $fixture->log), new OwnerAskText(), $askLedger ?? $ledger);
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $this->reads[] = 'ci';

        return new CiState(new CommitId($this->ciHead ?? $head->hash), array_map(static fn (CiRunState $state): CiRun => new CiRun(new CiRunOrigin('check', 'pull_request', null), $state, new DateTimeImmutable('2026-12-20T09:30:00+00:00')), $this->ci));
    }

    public function conflictsAtHead(string $project, ChangeId $change, CommitId $head): bool
    {
        return !$this->merges;
    }

    public function mergesIntoMain(string $project, ChangeId $change, CommitId $head): bool
    {
        $this->reads[] = 'merge';
        if ($this->duringMergeRead instanceof Closure) {
            ($this->duringMergeRead)();
        }

        return null === $this->mergeUnanswered ? $this->merges : throw $this->mergeUnanswered;
    }

    public function isCreatedByIntakt(ChangeId $change): bool
    {
        return !$this->byDependencyBot;
    }

    public function isCreatedByMaintainer(ChangeId $change): bool
    {
        return false;
    }

    public function isCreatedByDependencyBot(ChangeId $change): bool
    {
        $this->reads[] = 'author';

        return $this->authorUnanswered instanceof ForgeReadFailed ? throw $this->authorUnanswered : $this->byDependencyBot;
    }
}
