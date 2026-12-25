<?php

declare(strict_types=1);

namespace Intakt\Core\ReviewerForLoop\Infrastructure;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\ReviewStarted;
use Intakt\Core\Review\Contract\VerdictReceived;
use Intakt\Core\Review\Contract\VerdictStepDone;
use Intakt\Core\ReviewerForLoop\Domain\LoopHeads;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Built for one read of a project's rows and thrown away with it, because it gathers them in append order.
#[Exclude]
final class LoopHeadHistory
{
    /** @var array<string, LoopHeads> */
    private array $changes = [];
    /** @var array<string, array{string, string}> */
    private array $headsOfRounds = [];
    /** @var array<string, ReviewStarted> */
    private array $started = [];
    /** @var array<string, array<string, VerdictReceived>> */
    private array $verdicts = [];

    public function __construct(
        private readonly string $project,
        private readonly LedgerPayloads $payloads,
        private readonly LoopRounds $rounds,
    ) {
    }

    public function add(RecordedEvent $recorded): void
    {
        match ($recorded->event->kind) {
            LedgerEventKind::ReviewStarted => $this->addStart($recorded),
            LedgerEventKind::VerdictReceived => $this->addVerdict($recorded),
            LedgerEventKind::JudgeDone => $this->addJudgement($recorded),
            default => $this->addHead($recorded),
        };
    }

    /**
     * @return array<string, LoopHeads>
     */
    public function byChange(): array
    {
        return $this->changes;
    }

    private function addStart(RecordedEvent $recorded): void
    {
        $started = $this->payloads->of($recorded, ReviewStarted::class);

        if ($this->project === $started?->project) {
            $this->started[$started->round] = $started;
        }
    }

    // The latest of a reviewer, because one started again answers anew.
    private function addVerdict(RecordedEvent $recorded): void
    {
        $verdict = $this->payloads->of($recorded, VerdictReceived::class);

        if ($verdict instanceof VerdictReceived && isset($this->started[$verdict->round])) {
            $this->verdicts[$verdict->round][$verdict->reviewer] = $verdict;
        }
    }

    private function addJudgement(RecordedEvent $recorded): void
    {
        $round = PayloadFields::of($recorded)->text('round') ?? '';

        if (!isset($this->started[$round], $this->headsOfRounds[$round], $this->verdicts[$round])) {
            return;
        }

        $judged = $this->payloads->of($recorded, VerdictStepDone::class);

        if (!$judged instanceof VerdictStepDone) {
            return;
        }

        $outcome = $this->rounds->outcomeOf($this->started[$round], $this->verdicts[$round], $judged);

        if (!$outcome instanceof Decision) {
            return;
        }

        [$change, $head] = $this->headsOfRounds[$round];
        $this->changes[$change]->wasReviewed($recorded->recordedAt);

        if (Decision::Changes === $outcome) {
            $this->changes[$change]->wentBack($head);
        }
    }

    private function addHead(RecordedEvent $recorded): void
    {
        $fields = PayloadFields::of($recorded);
        $change = ChangeAddress::canonical($fields->text('change') ?? '');
        $head = $fields->text('head') ?? '';

        if ($this->project !== $fields->text('project') || '' === $change || '' === $head) {
            return;
        }

        $this->changes[$change] ??= new LoopHeads();
        $this->changes[$change]->saw($head, $recorded->recordedAt);

        if (LedgerEventKind::RoundQueued === $recorded->event->kind) {
            $this->headsOfRounds[$fields->text('round') ?? ''] = [$change, $head];
        }

        if (LedgerEventKind::RedCiSentBack === $recorded->event->kind) {
            $this->changes[$change]->wentBack($head);
        }
    }
}
