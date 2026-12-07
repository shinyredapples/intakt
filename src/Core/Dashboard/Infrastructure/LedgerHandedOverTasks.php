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

// One item per task's hand-over, from its first row (rows written before #4504 under two head-based keys for the same build share one item), until a build step of the same task is recorded after it, because a new build means a person let the task go on; read in append order, so the rule needs no clock. Shown before the hand-over's completion row too, so the owner sees it when the forge writes fail, and marked completed only by that row (#4504, D3).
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
        $keys = [];

        foreach ($this->withoutOvertaken($events) as $recorded) {
            match ($recorded->event->kind) {
                LedgerEventKind::TaskHandedOver => $this->withHandOver($items, $keys, $recorded),
                LedgerEventKind::HandOverCompleted => $this->completed($items, $keys, $recorded),
                LedgerEventKind::BuildStepEnded => $this->builtAgain($items, $keys, PayloadFields::of($recorded)),
                default => null,
            };
        }

        return array_values($items);
    }

    // Without a hand-over row keyed on an older build step than the task's newest one before it, because a build recorded without the hand-over lock can land between the step's read and the row's append, and that row belongs to a build already overtaken.
    /**
     * @param iterable<RecordedEvent> $events
     *
     * @return list<RecordedEvent>
     */
    private function withoutOvertaken(iterable $events): array
    {
        $kept = [];
        $steps = [];

        foreach ($events as $recorded) {
            $fields = PayloadFields::of($recorded);
            $of = $this->taskOf((string) $fields->text('project'), (string) $fields->text('task'));

            if (LedgerEventKind::BuildStepEnded === $recorded->event->kind) {
                $steps[$of] = $recorded->id->toRfc4122();
            } elseif ($this->isOvertaken($recorded, $fields->text('build_step'), $steps[$of] ?? null)) {
                continue;
            }

            $kept[] = $recorded;
        }

        return $kept;
    }

    // One item per task until its next build step, because rows written before hand-overs were keyed on the build step can name one build under two keys (#4504, D2). A key seen once stays taken, also after its item left, so a second row of one hand-over never brings it back.
    /**
     * @param array<string, HandOverItem> $items
     * @param array<string, ?string>      $keys
     */
    private function withHandOver(array &$items, array &$keys, RecordedEvent $recorded): void
    {
        $key = $recorded->event->subject;
        $fields = PayloadFields::of($recorded);
        $project = $fields->text('project');
        $task = $fields->text('task');
        $cause = OutcomeCause::tryFrom($fields->text('cause') ?? '');

        if (null === $key || array_key_exists($key, $keys) || null === $project || null === $task || !ctype_digit($task) || !$cause instanceof OutcomeCause) {
            return;
        }

        $of = $this->taskOf($project, $task);
        $keys[$key] = $of;
        $items[$of] ??= new HandOverItem($project, (int) $task, $cause, $recorded->recordedAt);
    }

    // Matched on the subject, because the completion row shares its hand-over's key, and any completed hand-over of the task since its build step labelled the issue and commented on it; a key whose item left changes nothing.
    /**
     * @param array<string, HandOverItem> $items
     * @param array<string, ?string>      $keys
     */
    private function completed(array &$items, array $keys, RecordedEvent $recorded): void
    {
        $of = null === $recorded->event->subject ? null : $keys[$recorded->event->subject] ?? null;

        if (null !== $of && isset($items[$of])) {
            $items[$of] = $items[$of]->completed($recorded->recordedAt);
        }
    }

    /**
     * @param array<string, HandOverItem> $items
     * @param array<string, ?string>      $keys
     */
    private function builtAgain(array &$items, array &$keys, PayloadFields $step): void
    {
        $project = $step->text('project');
        $task = $step->text('task');

        if (null === $project || null === $task) {
            return;
        }

        $of = $this->taskOf($project, $task);
        unset($items[$of]);
        $keys = array_map(static fn (?string $taskOf): ?string => $of === $taskOf ? null : $taskOf, $keys);
    }

    // Length-prefixed, so no project name can make another project's task.
    private function taskOf(string $project, string $task): string
    {
        return strlen($project).':'.$project.strlen($task).':'.$task;
    }

    private function isOvertaken(RecordedEvent $recorded, ?string $step, ?string $newest): bool
    {
        return LedgerEventKind::TaskHandedOver === $recorded->event->kind && null !== $step && null !== $newest && $newest !== $step;
    }
}
