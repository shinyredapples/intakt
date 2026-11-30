<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use DateTimeImmutable;
use Intakt\Core\Maintainer\Contract\HandOver;
use Intakt\Core\Maintainer\Contract\Holder;
use Intakt\Core\Maintainer\Contract\PriorityShare;
use Intakt\Plugin\WorkSource\Contract\Milestone;
use Intakt\Plugin\WorkSource\Contract\OpenTask;
use Intakt\Plugin\WorkSource\Contract\OpenWork;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use NoDiscard;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The three figures the weekly review reads, counted in plain code from the open tasks, so the model never counts.
#[Exclude]
final readonly class FlowReport
{
    /**
     * @param list<HandOver>      $handOvers
     * @param list<Milestone>     $overdueMilestones
     * @param list<Milestone>     $milestonesToClose
     * @param list<PriorityShare> $priorityMix
     */
    private function __construct(
        public array $handOvers,
        public array $overdueMilestones,
        public array $milestonesToClose,
        public array $priorityMix,
    ) {
    }

    // A held number that is no open task holds nothing, because a parked row can outlive its task's close.
    /**
     * @param array<int, Holder> $handedOver
     */
    #[NoDiscard]
    public static function of(OpenWork $work, array $handedOver, DateTimeImmutable $now): self
    {
        $pastDue = array_values(array_filter($work->milestones, static fn (Milestone $milestone): bool => $milestone->due instanceof DateTimeImmutable && $milestone->due < $now));
        usort($pastDue, static fn (Milestone $a, Milestone $b): int => [$a->due, $a->number] <=> [$b->due, $b->number]);

        return new self(
            self::handOversOf($work->tasks, $handedOver),
            array_values(array_filter($pastDue, static fn (Milestone $milestone): bool => [] !== $milestone->openTasks)),
            array_values(array_filter($pastDue, static fn (Milestone $milestone): bool => 0 === $milestone->openItems)),
            self::priorityMixOf($work->tasks),
        );
    }

    // Past the threshold is a finding for the session and nothing else, because a priority label is the owner's word and plain code never relabels.
    public function hasTooManyUrgent(float $threshold): bool
    {
        $urgent = array_find($this->priorityMix, static fn (PriorityShare $share): bool => TaskPriority::Urgent === $share->priority);

        return $urgent instanceof PriorityShare && $urgent->share > $threshold;
    }

    // Most held first, then the lower number, because the order is the one hand-overs are offered to the Maintainer's sessions in.
    /**
     * @param list<OpenTask>     $tasks
     * @param array<int, Holder> $handedOver
     *
     * @return list<HandOver>
     */
    private static function handOversOf(array $tasks, array $handedOver): array
    {
        $waiting = [];
        foreach ($tasks as $task) {
            foreach ($task->waitsFor as $target) {
                $waiting[$target->value][] = $task->number;
            }
        }

        $handOvers = array_map(
            static fn (OpenTask $task): HandOver => new HandOver($task, $handedOver[$task->number], count(self::behind($task->number, $waiting))),
            array_values(array_filter($tasks, static fn (OpenTask $task): bool => isset($handedOver[$task->number]))),
        );
        usort($handOvers, static fn (HandOver $a, HandOver $b): int => [$b->openTasksBehind, $a->task->number] <=> [$a->openTasksBehind, $b->task->number]);

        return $handOvers;
    }

    // Each task once and never the one asked about, so a cycle of waits ends.
    /**
     * @param array<int, list<int>> $waiting
     *
     * @return array<int, true>
     */
    private static function behind(int $number, array $waiting): array
    {
        $seen = [$number => true];
        $queue = [$number];
        while ([] !== $queue) {
            foreach ($waiting[array_pop($queue)] ?? [] as $next) {
                if (!isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = $next;
                }
            }
        }
        unset($seen[$number]);

        return $seen;
    }

    /**
     * @param list<OpenTask> $tasks
     *
     * @return list<PriorityShare>
     */
    private static function priorityMixOf(array $tasks): array
    {
        if ([] === $tasks) {
            return [];
        }

        return array_map(static function (TaskPriority $priority) use ($tasks): PriorityShare {
            $count = count(array_filter($tasks, static fn (OpenTask $task): bool => $task->priority === $priority));

            return new PriorityShare($priority, $count, $count / count($tasks));
        }, TaskPriority::cases());
    }
}
