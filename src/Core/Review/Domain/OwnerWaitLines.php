<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Domain;

use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;

// The owner's queue as its ledger lines tell it, in append order, because the place of a commit's first line is its age. With the waits of the held pushes, because the start of one is what takes its push out of the queue.
final readonly class OwnerWaitLines
{
    public const array KINDS = [LedgerEventKind::OwnerWaitQueued, LedgerEventKind::OwnerPlaceTaken, LedgerEventKind::OwnerPlaceReturned, LedgerEventKind::OwnerWaitEnded, LedgerEventKind::PushApprovalAsked, LedgerEventKind::PushApprovalEnded];

    /** @var array<string, StandingOwnerWait> */
    private array $byKey;

    private int $next;

    /**
     * @param iterable<RecordedEvent> $lines
     */
    public function __construct(iterable $lines)
    {
        $byKey = [];
        $position = 0;

        foreach ($lines as $line) {
            $fields = PayloadFields::of($line);
            $request = QueuedRequest::ofLine($fields);
            $newest = $byKey[$request->key()] ?? null;
            $before = $newest?->request->commit() === $request->commit() ? $newest : null;
            ++$position;

            // An end that names another commit is late, because a newer one has joined since.
            if (!$before instanceof StandingOwnerWait && in_array($line->event->kind, [LedgerEventKind::OwnerWaitEnded, LedgerEventKind::PushApprovalEnded], true)) {
                continue;
            }

            // The one before when the line names none, because the lines of a held push's wait hold no priority.
            $priority = TaskPriority::tryFrom($fields->text('priority') ?? '') ?? $before->priority ?? TaskPriority::Normal;
            // Its first place also after it left, because a head that was unready for a moment must not lose its turn to a younger one.
            $byKey[$request->key()] = new StandingOwnerWait($request, $priority, $line->event->kind, $before->since ?? $position, $position);
        }

        $this->byKey = $byKey;
        $this->next = $position + 1;
    }

    // Null also once the pull request or the task has a newer commit, because the older one's place ends with it.
    public function of(QueuedRequest $request): ?StandingOwnerWait
    {
        $standing = $this->byKey[$request->key()] ?? null;

        return $standing?->request->commit() === $request->commit() && !$standing->hasEnded() ? $standing : null;
    }

    // Another commit that joined or the request's own that left, because either can be newer than what the request was looked at with. The same commit keeps its age across waits, so only the last position tells two ends apart.
    public function changedSince(self $earlier, QueuedRequest $request): bool
    {
        $now = $this->byKey[$request->key()] ?? null;
        $before = $earlier->byKey[$request->key()] ?? null;
        $isItsOwn = $now?->request->commit() === $request->commit();
        if ($isItsOwn && ($now->isQueued() || $now->holdsAPlace())) {
            return false;
        }

        return $now?->since !== $before?->since || ($isItsOwn && $now->lastPosition !== $before?->lastPosition);
    }

    // Whichever commit is queued, because the one that leaves may be a revision nobody holds any more.
    public function queuedInPlaceOf(QueuedRequest $request): ?StandingOwnerWait
    {
        $standing = $this->byKey[$request->key()] ?? null;

        return true === $standing?->isQueued() ? $standing : null;
    }

    // Behind every request of its priority unless it joined before, because a newcomer must not pass an older one.
    public function joining(QueuedRequest $request, TaskPriority $priority): StandingOwnerWait
    {
        $before = $this->byKey[$request->key()] ?? null;

        return new StandingOwnerWait($request, $priority, LedgerEventKind::OwnerWaitQueued, $before?->request->commit() === $request->commit() ? $before->since : $this->next, $this->next);
    }

    // Without the held pushes, because their places are counted from their recorded waits.
    /**
     * @return list<ListedHead>
     */
    public function headsHoldingAPlace(): array
    {
        $holding = array_filter($this->byKey, static fn (StandingOwnerWait $standing): bool => $standing->holdsAPlace());

        return array_values(array_filter(array_map(static fn (StandingOwnerWait $standing): object => $standing->request->about, $holding), static fn (object $about): bool => $about instanceof ListedHead));
    }

    /**
     * @return array<string, StandingOwnerWait>
     */
    public function queued(): array
    {
        return array_filter($this->byKey, static fn (StandingOwnerWait $standing): bool => $standing->isQueued());
    }

    // Without the request's own entry, because one whose priority fell would otherwise wait behind itself.
    /**
     * @return array<string, StandingOwnerWait>
     */
    public function queuedBesides(QueuedRequest $request): array
    {
        return array_diff_key($this->queued(), [$request->key() => true]);
    }

    // By the priorities of now, under the keys of queuedBesides(), because a queued line holds the one of its last look.
    /**
     * @param array<string, TaskPriority> $priorities
     *
     * @return list<QueuedRequest>
     */
    public function queuedBefore(StandingOwnerWait $joining, array $priorities): array
    {
        $before = array_filter(
            $this->queuedBesides($joining->request),
            static fn (StandingOwnerWait $standing, string $key): bool => $standing->withPriority($priorities[$key] ?? $standing->priority)->goesBefore($joining),
            ARRAY_FILTER_USE_BOTH,
        );

        return array_values(array_map(static fn (StandingOwnerWait $standing): QueuedRequest => $standing->request, $before));
    }
}
