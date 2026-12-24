<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;

// A cycle is one pull request opened for the task or one accepted rework of it, up to the task's merge, because each of them is a head that had to pass the review (docs/architecture/task-report.md).
final readonly class LedgerMergeCycles
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    /**
     * @param list<OpenedPullRequest>       $pulls
     * @param array<int, DateTimeImmutable> $merges
     *
     * @return array<int, int>
     */
    public function of(string $project, array $pulls, array $merges): array
    {
        $cycles = array_fill_keys(array_keys($merges), 0);

        foreach ($pulls as $pull) {
            $cycles[$pull->task] += $pull->openedAt <= $merges[$pull->task] ? 1 : 0;
        }

        // At least the merged pull request's own, because the forge's clock can put a quick merge before the row that recorded the opening.
        $cycles = array_map(static fn (int $opened): int => max(1, $opened), $cycles);

        foreach ($this->reworksOf($project, array_column($pulls, 'task', 'change')) as [$task, $acceptedAt]) {
            $cycles[$task] += $acceptedAt <= $merges[$task] ? 1 : 0;
        }

        return $cycles;
    }

    // Without a merge of main after a blocker, because nothing sent that head back.
    /**
     * @param array<string, int> $taskOfChange
     *
     * @return list<array{int, DateTimeImmutable}>
     */
    private function reworksOf(string $project, array $taskOfChange): array
    {
        $reworks = [];

        foreach ($this->ledger->readOfKind(LedgerEventKind::ReworkAccepted) as $recorded) {
            $fields = PayloadFields::of($recorded);
            $task = $taskOfChange[ChangeAddress::canonical($fields->text('change') ?? '')] ?? null;

            if (null !== $task && $project === $fields->text('project') && null === $fields->text('blocker_merge')) {
                $reworks[] = [$task, $recorded->recordedAt];
            }
        }

        return $reworks;
    }
}
