<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Intakt\Core\Lanes\Domain\RedCiSendBack;
use Intakt\Core\Lanes\Domain\ReviewLaneHead;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// Kept in the ledger, because the count runs over every head the change pushed, and a queued entry ends with each review that takes it.
final readonly class RedCiSendBacks
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Length-prefixed, so no project name can end in a way that makes two changes share a subject; hashed, so a long address still fits the subject column.
    public static function subjectOf(string $project, string $change): string
    {
        return 'red-ci-'.hash('sha256', strlen($project).':'.$project.strlen($change).':'.$change);
    }

    public function isSentBack(ReviewLaneHead $head): bool
    {
        return [] !== array_filter($this->of($head->project, $head->change), static fn (PayloadFields $fields): bool => $head->head === $fields->text('head'));
    }

    public function countedCycles(string $project, string $change): int
    {
        return count(array_filter($this->of($project, $change), static fn (PayloadFields $fields): bool => 'yes' === $fields->text('counts_as_cycle')));
    }

    public function inARowAt(string $project, string $change, int $cycles): int
    {
        return count(array_filter($this->of($project, $change), static fn (PayloadFields $fields): bool => $cycles === $fields->number('cycles')));
    }

    // The ledger's answer, because a send-back it refused is no send-back and the next turn records it again.
    public function record(RedCiSendBack $sendBack): bool
    {
        $head = $sendBack->head;
        $payload = json_encode([
            'project' => $head->project,
            'change' => $head->change,
            'head' => $head->head,
            'cycles' => $sendBack->cycles,
            'in_a_row' => $sendBack->inARow,
            'counts_as_cycle' => $sendBack->countsAsCycle() ? 'yes' : 'no',
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);

        return $this->ledger->append(new LedgerEvent(LedgerEventKind::RedCiSentBack, $payload, self::subjectOf($head->project, $head->change)))->succeeded();
    }

    /**
     * @return list<PayloadFields>
     */
    private function of(string $project, string $change): array
    {
        $fields = [];
        foreach ($this->ledger->readOfKindAbout(LedgerEventKind::RedCiSentBack, self::subjectOf($project, $change)) as $recorded) {
            $fields[] = $this->fieldsOf($recorded, $project, $change);
        }

        return array_values(array_filter($fields));
    }

    // Checked against the change too, because a subject is a hash and the row must name what the count is about.
    private function fieldsOf(RecordedEvent $recorded, string $project, string $change): ?PayloadFields
    {
        $fields = PayloadFields::of($recorded);

        return $project === $fields->text('project') && $change === $fields->text('change') ? $fields : null;
    }
}
