<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Closure;
use DateTimeImmutable;
use Intakt\Core\Git\Contract\DecisionHeads;
use Intakt\Core\Git\Contract\HeadDecisionContent;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Git\Contract\ProtectedDiff;
use Intakt\Core\Git\Contract\ProtectedHeads;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Infrastructure\HeldCredentialRedactor;
use Intakt\Core\Platform\Infrastructure\HeldCredentials;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\DecisionReadings;
use Intakt\Core\Review\UseCase\PublishVerdict\EarlyOwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\FinalAskReadiness;
use Intakt\Core\Review\UseCase\PublishVerdict\LaterRounds;
use Intakt\Core\Review\UseCase\PublishVerdict\OwedVerdictRequests;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAsks;
use Intakt\Core\Review\UseCase\PublishVerdict\OwnerAskText;
use Intakt\Core\Review\UseCase\PublishVerdict\UnreadHeads;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictNeeds;
use Intakt\Core\Review\UseCase\PublishVerdict\VerdictsBehindRequests;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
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
use Intakt\Plugin\Forge\Contract\HeadBases;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\HeadConflicts;
use Intakt\Plugin\Language\Contract\DependencyDecision;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\StoredSerializerFactory;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Answers as the forge does for a head that is ready for the owner by default; a test changes one answer, so each case shows the one condition it misses.
final class ReadinessWorld implements HeadChecks, HeadConflicts, ChangeAuthorship, DecisionHeads, HeadBases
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
        $later = new LaterRounds($fixture->transactions(), $fixture->unjudgedRounds(), $fixture->verdictsForTheLoop());

        $forge = new QuestionWorld();
        $text = new OwnerAskText(new HeldCredentialRedactor(new Redaction(), new HeldCredentials([])));
        $early = new EarlyOwnerAsks(new HandedOverChanges($ledger), new WatchedHeads($ledger), new DecisionReadings(new WatchedHeads($ledger), $this, $this, new ShownLandingBoard(), $ledger, new UnreadHeads(new ArrayAdapter(), new MockClock())), $this, new ChangePublications(new LockFactory(new InMemoryStore())), $text, $forge, $forge);

        return new OwnerAsks(new HandedOverChanges($ledger), $protected, $this, new WatchedHeads($ledger), new FinalAskReadiness($later, $this, $this, $fixture->log), $later, $text, $askLedger ?? $ledger, $early, $forge, new VerdictsBehindRequests($forge, $fixture->transactions(), self::needs()), $fixture->transactions(), $fixture->ownerPlaces());
    }

    public static function owedRequests(RoundFixture $fixture, OwnerAsks $asks): OwedVerdictRequests
    {
        return new OwedVerdictRequests(new WatchedHeads($fixture->ledger()), $fixture->transactions(), self::needs(), $asks, new ChangePublications(new LockFactory(new InMemoryStore())));
    }

    // A head that shows no decision, so these tests see the request at the end alone.
    public function of(string $project, string $head, string $newestMainInHead): HeadDecisionContent
    {
        return new HeadDecisionContent(new ProtectedDiff(new Paths(), 'none'), DependencyDecision::of([], [], 'none'));
    }

    public function newestMainIn(string $project, ChangeId $change, CommitId $head): CommitId
    {
        return $head;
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

    private static function needs(): VerdictNeeds
    {
        return new VerdictNeeds(new StoredVerdicts(StoredSerializerFactory::create()));
    }
}
