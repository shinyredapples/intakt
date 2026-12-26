<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\LoopHeads;
use Intakt\Core\ReviewerForLoop\Domain\LoopPullRequest;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskReport;
use Intakt\Core\ReviewerForLoop\Domain\TaskTokens;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PullRequestHistory;

// Told apart by the author the forge names and by Intakt's own hand-over rows, never by a title, label or branch, because anyone can shape those.
final readonly class LoopTasks
{
    // In one read, because only the order in the ledger tells whether a newer head followed a send-back and which round a hand-over belongs to. Not task_handed_over, because only Intakt's own builds record it.
    private const array KINDS = [
        LedgerEventKind::HeadPending,
        LedgerEventKind::HeadRed,
        LedgerEventKind::RoundQueued,
        LedgerEventKind::RedCiSentBack,
        LedgerEventKind::ReviewStarted,
        LedgerEventKind::VerdictReceived,
        LedgerEventKind::JudgeDone,
        LedgerEventKind::ReviewCyclesHandedOver,
        LedgerEventKind::CiStartHandedOver,
        LedgerEventKind::HeadSplitRequested,
        LedgerEventKind::RecurringP1HandedOver,
    ];

    public function __construct(
        private PullRequestHistory $forge,
        private HandedOverChanges $handedOver,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private LoopRounds $rounds,
        private LedgerCallTokens $callTokens,
    ) {
    }

    /**
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    public function of(string $project, string $account, Week $week): LoopTaskReport
    {
        $listed = $this->forge->of($project);
        $own = array_values(array_filter($listed->all, fn (PastPullRequest $pull): bool => $this->isTheLoops($pull, $account, $project)));
        $byChange = $this->headsByChange($project);
        $heads = array_map(static fn (PastPullRequest $pull): LoopHeads => $byChange[ChangeAddress::canonical($pull->id->value)] ?? new LoopHeads(), $own);
        $tokens = $this->callTokens->ofRounds($project, $this->roundsOfMergedTasks($own, $heads, $week), $week);
        $pulls = array_map(static fn (int $index): LoopPullRequest => new LoopPullRequest($own[$index], $heads[$index], $tokens[$index] ?? TaskTokens::counted(0)), array_keys($own));

        return new LoopTaskReport($week, $pulls, $listed->complete);
    }

    // The author first, because it is at hand and each look for a hand-over reads the ledger.
    private function isTheLoops(PastPullRequest $pull, string $account, string $project): bool
    {
        return null !== $pull->author
            && 0 === strcasecmp($account, $pull->author)
            && !$this->handedOver->isHandedToIntakt($project, $pull->id->value);
    }

    /**
     * @return array<string, LoopHeads>
     */
    private function headsByChange(string $project): array
    {
        $history = new LoopHeadHistory($project, $this->payloads, $this->rounds);

        foreach ($this->ledger->readOfKinds(...self::KINDS) as $recorded) {
            $history->add($recorded);
        }

        return $history->byChange();
    }

    // Only of tasks with a merge in the week, because no other task shows tokens and each round costs a search of the ledger's calls.
    /**
     * @param list<PastPullRequest> $pulls
     * @param list<LoopHeads>       $heads
     *
     * @return array<string, int>
     */
    private function roundsOfMergedTasks(array $pulls, array $heads, Week $week): array
    {
        $merged = array_filter($pulls, static fn (PastPullRequest $pull): bool => $pull->mergedAt instanceof DateTimeImmutable && $week->holds($pull->mergedAt));
        $tasks = array_merge(...array_values(array_map(static fn (PastPullRequest $pull): array => [...$pull->closes], $merged)));
        $rounds = [];

        foreach ($pulls as $index => $pull) {
            if ([] !== array_intersect([...$pull->closes], $tasks)) {
                $rounds += array_fill_keys($heads[$index]->roundsCountedBefore($week), $index);
            }
        }

        return $rounds;
    }
}
