<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Merge\Contract\LandedChanges;
use Intakt\Core\Review\Contract\BudgetOutcome;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\LandedBudgetMerges;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundState;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Override;
use Symfony\Component\Uid\Uuid;

final readonly class StoredBudgetMerges implements LandedBudgetMerges
{
    public function __construct(
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private EntityManagerInterface $entities,
        private ReviewRounds $rounds,
        private LandedChanges $landings,
    ) {
    }

    #[Override]
    public function newestFirst(): array
    {
        $merging = $this->roundsMergingAtTheBudget();
        $merged = [];
        foreach ($this->changesOf($merging) as [$project, $change]) {
            foreach ($this->landings->of($project, $change) as $landed) {
                if ($this->isDecidedByOneOf($landed, $merging)) {
                    $merged[] = $landed;
                }
            }
        }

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
            $judged = $this->payloads->of($recorded, VerdictStepDone::class);

            if ($judged instanceof VerdictStepDone && BudgetOutcome::Merge === $judged->budget) {
                $merging[$judged->round] = true;
            }
        }

        return $merging;
    }

    // Each change once, because a change the budget merged on two heads must not be listed twice; read as columns, because loading a round loads its diff.
    /**
     * @param array<string, true> $merging
     *
     * @return list<array{string, string}>
     */
    private function changesOf(array $merging): array
    {
        if ([] === $merging) {
            return [];
        }

        /** @var list<array{id: Uuid, project: string, change: string}> $rows */
        $rows = $this->entities->createQuery(sprintf('SELECT r.id AS id, r.subject.project AS project, r.change.change AS change FROM %s r WHERE r.state = :judged', ReviewRound::class))
            ->setParameter('judged', RoundState::Judged->value)
            ->getArrayResult();

        $changes = [];
        foreach ($rows as $row) {
            if (isset($merging[$row['id']->toRfc4122()])) {
                $change = ChangeAddress::canonical($row['change']);
                $changes[serialize([$row['project'], $change])] = [$row['project'], $change];
            }
        }

        return array_values($changes);
    }

    // The newest judged round of the reviewed head, as the follow-up filing reads it, so a later round of that head replaces an earlier budget decision.
    /**
     * @param array<string, true> $merging
     */
    private function isDecidedByOneOf(ChangeLanded $landed, array $merging): bool
    {
        $round = $this->rounds->latestJudgedAt($landed->project, $landed->change, $landed->reviewedHead);

        return $round instanceof ReviewRound && isset($merging[$round->id()->toRfc4122()]);
    }
}
