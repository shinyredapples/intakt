<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// The owner's queue as its ledger lines tell it, in append order, because the place of a head's first line is its age.
final readonly class OwnerWaitLines
{
    public const array KINDS = [LedgerEventKind::OwnerWaitQueued, LedgerEventKind::OwnerPlaceTaken, LedgerEventKind::OwnerPlaceReturned, LedgerEventKind::OwnerWaitEnded];

    /** @var array<string, StandingOwnerWait> */
    private array $byChange;

    private int $next;

    /**
     * @param iterable<RecordedEvent> $lines
     */
    public function __construct(iterable $lines)
    {
        $byChange = [];
        $position = 0;

        foreach ($lines as $line) {
            $fields = PayloadFields::of($line);
            $head = new ListedHead($fields->text('project') ?? '', $fields->text('change') ?? '', $fields->text('head') ?? '');
            $before = $byChange[self::keyOf($head)] ?? null;
            ++$position;

            // An end that names another head is late, because the pull request's newer head has joined since.
            if (LedgerEventKind::OwnerWaitEnded === $line->event->kind && $before?->head->head !== $head->head) {
                continue;
            }

            $priority = TaskPriority::tryFrom($fields->text('priority') ?? '') ?? TaskPriority::Normal;
            // Its first place also after it left, because a head that was unready for a moment must not lose its turn to a younger one.
            $byChange[self::keyOf($head)] = new StandingOwnerWait($head, $priority, $line->event->kind, $before?->head->head === $head->head ? $before->since : $position);
        }

        $this->byChange = $byChange;
        $this->next = $position + 1;
    }

    // Null also once the pull request has a newer head, because the older one's place ends with it.
    public function of(ListedHead $head): ?StandingOwnerWait
    {
        $standing = $this->byChange[self::keyOf($head)] ?? null;

        return $standing instanceof StandingOwnerWait && $standing->head->head === $head->head && !$standing->hasEnded() ? $standing : null;
    }

    // Behind every head of its priority unless it joined before, because a newcomer must not pass an older one.
    public function joining(ListedHead $head, TaskPriority $priority): StandingOwnerWait
    {
        $before = $this->byChange[self::keyOf($head)] ?? null;

        return new StandingOwnerWait($head, $priority, LedgerEventKind::OwnerWaitQueued, $before?->head->head === $head->head ? $before->since : $this->next);
    }

    /**
     * @return list<ListedHead>
     */
    public function holdingAPlace(): array
    {
        return $this->headsOf(array_filter($this->byChange, static fn (StandingOwnerWait $standing): bool => $standing->holdsAPlace()));
    }

    // Without the head's own entry, because a head whose priority fell would otherwise wait behind itself.
    /**
     * @return array<string, StandingOwnerWait>
     */
    public function queuedBesides(ListedHead $head): array
    {
        return array_diff_key(array_filter($this->byChange, static fn (StandingOwnerWait $standing): bool => $standing->isQueued()), [self::keyOf($head) => true]);
    }

    // By the priorities of now, under the keys of queuedBesides(), because a queued head's line holds the one of its last look.
    /**
     * @param array<string, TaskPriority> $priorities
     *
     * @return list<ListedHead>
     */
    public function queuedBefore(StandingOwnerWait $joining, array $priorities): array
    {
        return $this->headsOf(array_filter(
            $this->queuedBesides($joining->head),
            static fn (StandingOwnerWait $standing, string $change): bool => $standing->withPriority($priorities[$change] ?? $standing->priority)->goesBefore($joining),
            ARRAY_FILTER_USE_BOTH,
        ));
    }

    /**
     * @param array<string, StandingOwnerWait> $standing
     *
     * @return list<ListedHead>
     */
    private function headsOf(array $standing): array
    {
        return array_values(array_map(static fn (StandingOwnerWait $wait): ListedHead => $wait->head, $standing));
    }

    // Encoded as a list, so no project name can end where the address begins.
    private static function keyOf(ListedHead $head): string
    {
        return json_encode([$head->project, ChangeAddress::canonical($head->change)], JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
    }
}
