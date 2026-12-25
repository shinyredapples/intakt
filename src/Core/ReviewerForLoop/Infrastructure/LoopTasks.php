<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\ReviewerForLoop\Domain\LoopHeads;
use Intakt\Core\ReviewerForLoop\Domain\LoopPullRequest;
use Intakt\Core\ReviewerForLoop\Domain\LoopTaskReport;
use Intakt\Core\ReviewerForLoop\Domain\Week;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\PastPullRequest;
use Intakt\Plugin\Forge\Contract\PullRequestHistory;

// Told apart by the author the forge names and by Intakt's own hand-over rows, never by a title, label or branch, because anyone can shape those.
final readonly class LoopTasks
{
    // Heads and reviews in one read, because only their order in the ledger tells whether a newer head followed a send-back.
    private const array KINDS = [
        LedgerEventKind::HeadPending,
        LedgerEventKind::HeadRed,
        LedgerEventKind::RoundQueued,
        LedgerEventKind::RedCiSentBack,
        LedgerEventKind::ReviewStarted,
        LedgerEventKind::VerdictReceived,
        LedgerEventKind::JudgeDone,
    ];

    public function __construct(
        private PullRequestHistory $forge,
        private HandedOverChanges $handedOver,
        private Ledger $ledger,
        private LedgerPayloads $payloads,
        private LoopRounds $rounds,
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
        $heads = $this->headsByChange($project);

        return new LoopTaskReport($week, array_map(static fn (PastPullRequest $pull): LoopPullRequest => new LoopPullRequest($pull, $heads[ChangeAddress::canonical($pull->id->value)] ?? new LoopHeads()), $own), $listed->complete);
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
}
