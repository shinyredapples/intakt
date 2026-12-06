<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Build\Contract\OutcomeCause;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;

// One item per hand-over key, from its first row, until a build step of the same task is recorded after it, because a new build means a person let the task go on; read in append order, so the rule needs no clock. Shown before the hand-over's completion row too, so the owner sees it when the forge writes fail, and marked completed only by that row (#4504, D3).
final readonly class LedgerHandedOverTasks
{
    public function __construct(
        private Ledger $ledger,
    ) {
    }

    // Narrowed to the rows that name a handed-over task, because the You badge reads this on every page.
    /**
     * @return list<HandOverItem>
     */
    public function stillWaiting(): array
    {
        $tasks = array_unique(array_map(
            static fn (RecordedEvent $recorded): string => '"task":'.json_encode(PayloadFields::of($recorded)->text('task'), JSON_THROW_ON_ERROR),
            [...$this->ledger->readOfKind(LedgerEventKind::TaskHandedOver)],
        ));

        if ([] === $tasks) {
            return [];
        }

        return $this->in($this->ledger->readOfKindsMentioning(new Mentions(...$tasks), LedgerEventKind::TaskHandedOver, LedgerEventKind::HandOverCompleted, LedgerEventKind::BuildStepEnded));
    }

    // In append order, because a build step recorded after a hand-over is what takes its item away.
    /**
     * @param iterable<RecordedEvent> $events
     *
     * @return list<HandOverItem>
     */
    public function in(iterable $events): array
    {
        $items = [];

        foreach ($events as $recorded) {
            $items = match ($recorded->event->kind) {
                LedgerEventKind::TaskHandedOver => $this->withHandOver($items, $recorded),
                LedgerEventKind::HandOverCompleted => $this->completed($items, $recorded),
                LedgerEventKind::BuildStepEnded => $this->builtAgain($items, PayloadFields::of($recorded)),
                default => $items,
            };
        }

        return array_values(array_filter($items));
    }

    // A key seen once stays taken, also after its item left, so a second row of one hand-over never brings it back.
    /**
     * @param array<string, ?HandOverItem> $items
     *
     * @return array<string, ?HandOverItem>
     */
    private function withHandOver(array $items, RecordedEvent $recorded): array
    {
        $key = $recorded->event->subject;
        $fields = PayloadFields::of($recorded);
        $project = $fields->text('project');
        $task = $fields->text('task');
        $cause = OutcomeCause::tryFrom($fields->text('cause') ?? '');

        if (null === $key || array_key_exists($key, $items) || null === $project || null === $task || !ctype_digit($task) || !$cause instanceof OutcomeCause) {
            return $items;
        }

        return [...$items, $key => new HandOverItem($project, (int) $task, $cause, $recorded->recordedAt)];
    }

    // Matched on the subject alone, because the completion row shares its hand-over's key, and a row of a key without a waiting item changes nothing.
    /**
     * @param array<string, ?HandOverItem> $items
     *
     * @return array<string, ?HandOverItem>
     */
    private function completed(array $items, RecordedEvent $recorded): array
    {
        $key = $recorded->event->subject;
        $item = null === $key ? null : $items[$key] ?? null;

        return $item instanceof HandOverItem ? [...$items, $key => $item->completed($recorded->recordedAt)] : $items;
    }

    /**
     * @param array<string, ?HandOverItem> $items
     *
     * @return array<string, ?HandOverItem>
     */
    private function builtAgain(array $items, PayloadFields $step): array
    {
        return array_map(
            static fn (?HandOverItem $item): ?HandOverItem => $item instanceof HandOverItem && $item->project === $step->text('project') && (string) $item->task === $step->text('task') ? null : $item,
            $items,
        );
    }
}
