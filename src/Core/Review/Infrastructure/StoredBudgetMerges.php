<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\CompletedLandings;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\LandedBudgetMerges;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\LatestJudgedRounds;
use Override;
use Symfony\Component\Uid\Uuid;

// Read once per project and as columns, never once per merge, because the owner's page lists every merge ever made and a loaded round brings its diff.
final readonly class StoredBudgetMerges implements LandedBudgetMerges
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private EntityManagerInterface $entities,
        private LatestJudgedRounds $latestRounds,
        private CompletedLandings $landings,
    ) {
    }

    #[Override]
    public function newestFirst(): array
    {
        $merging = $this->roundsMergingAtTheBudget();
        $merged = [];
        foreach ($this->changesByProject($merging) as $project => $changes) {
            $landings = $this->landingsOf((string) $project, $changes);
            $merged[] = $this->decidedByOneOf($merging, (string) $project, $landings);
        }

        $merged = array_merge(...$merged);
        usort($merged, static fn (ChangeLanded $one, ChangeLanded $other): int => $other->landedAt <=> $one->landedAt);

        return $merged;
    }

    /**
     * @return array<string, true>
     */
    private function roundsMergingAtTheBudget(): array
    {
        $merging = [];
        foreach ($this->ledger->readOfKind(LedgerEventKind::JudgeDone) as $recorded) {
            // Check the marker first because decoding every finding dominates the reviews list. Candidates still need a valid verdict.
            $fields = json_decode($recorded->event->payload, true);
            if (!is_array($fields) || BudgetOutcome::Merge->value !== ($fields['budget'] ?? null)) {
                continue;
            }

            $judged = $this->payloads->of($recorded, VerdictStepDone::class);

            if ($judged instanceof VerdictStepDone && BudgetOutcome::Merge === $judged->budget) {
                $merging[$judged->round] = true;
            }
        }

        return $merging;
    }

    // By canonical address, because the forge and the rounds spell a pull request differently.
    /**
     * @param array<string, true> $merging
     *
     * @return array<int|string, array<int|string, true>>
     */
    private function changesByProject(array $merging): array
    {
        if ([] === $merging) {
            return [];
        }

        /** @var iterable<array{id: Uuid, project: string, change: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.id AS id, r.subject.project AS project, r.change.change AS change FROM %s r WHERE r.state = :judged', ReviewRound::class))
            ->setParameter('judged', RoundState::Judged->value)
            ->toIterable(hydrationMode: Query::HYDRATE_ARRAY);

        $changes = [];
        foreach ($rows as $row) {
            if (isset($merging[$row['id']->toRfc4122()])) {
                $changes[$row['project']][ChangeAddress::canonical($row['change'])] = true;
            }
        }

        return $changes;
    }

    /**
     * @param array<int|string, true> $changes
     *
     * @return array<int, ChangeLanded>
     */
    private function landingsOf(string $project, array $changes): array
    {
        return array_filter($this->landings->in($project), static fn (ChangeLanded $landed): bool => isset($changes[ChangeAddress::canonical($landed->change)]));
    }

    // The newest judged round of the reviewed head, as the follow-up filing reads it, so a later round of that head replaces an earlier budget decision.
    /**
     * @param array<string, true>      $merging
     * @param array<int, ChangeLanded> $landings
     *
     * @return array<int, ChangeLanded>
     */
    private function decidedByOneOf(array $merging, string $project, array $landings): array
    {
        $latest = $this->latestRounds->idsAt($project, $landings);

        return array_filter($landings, static fn (int $key): bool => isset($latest[$key], $merging[$latest[$key]]), ARRAY_FILTER_USE_KEY);
    }
}
