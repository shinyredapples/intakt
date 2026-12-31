<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Domain\OwnerWaitCapMustBePositive;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\Domain\StandingOwnerWait;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// The few places of heads that wait for the owner, shared by every project of the install, because the owner reads one queue. The count and the reservation under one lock, because two workers that both read the last free place would both ask; the lines that only free something need none, because a count that misses them is too high and never too low: docs/design/05-architecture/08-merge.md
final readonly class OwnerPlaces
{
    private const string LOCK = 'owner-places';

    public function __construct(
        private Ledger $ledger,
        private LockFactory $locks,
        private HeadsBeforeTheOwner $heads,
        private PushesBeforeTheOwner $pushes,
        private IssueOfChange $issues,
        private WorkSource $work,
        #[Autowire(param: ReviewServices::OWNER_WAIT_CAP)]
        private int $cap,
    ) {
        if ($cap < 1) {
            throw OwnerWaitCapMustBePositive::given($cap);
        }
    }

    // False once the head stands in the queue instead. The priorities read before the lock, because the read can reach the forge, and anew at each try for every queued head, because the owner may change one while its head is queued and has not looked again.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function take(ListedHead $head): bool
    {
        $lines = $this->lines();
        $before = $lines->of($head);
        if (true === $before?->holdsAPlace()) {
            return true;
        }

        $priority = $this->priorityOf($head) ?? $before->priority ?? TaskPriority::Normal;
        $others = $this->prioritiesBesides($head, $lines);
        $this->freeThePlacesOfEndedTasks($head);
        $lock = $this->locks->createLock(self::LOCK);
        if (!$lock->acquire()) {
            throw OwnerPlaceNotDecided::whileAnotherHeadIsDecided();
        }

        try {
            return $this->takenOrQueued($head, $priority, $others);
        } finally {
            $lock->release();
        }
    }

    // After an ask that failed. The head keeps its age but holds nobody back until it is tried again, because a request that always fails would otherwise block the queue for good.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function giveBack(ListedHead $head): void
    {
        $standing = $this->lines()->of($head);
        if (true === $standing?->holdsAPlace()) {
            $this->record(LedgerEventKind::OwnerPlaceReturned, $head, $standing->priority);
        }
    }

    // Nothing for a head that neither waits nor holds a place, so a caller need not know which.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function leave(ListedHead $head): void
    {
        $standing = $this->lines()->of($head);
        if ($standing instanceof StandingOwnerWait) {
            $this->record(LedgerEventKind::OwnerWaitEnded, $head, $standing->priority);
        }
    }

    private function lines(): OwnerWaitLines
    {
        return new OwnerWaitLines($this->ledger->readOfKinds(...OwnerWaitLines::KINDS));
    }

    // The task's own priority and never a label of the pull request, because only a task's label is checked for who set it. Null for a pull request no task stands behind and for a task that cannot be read now.
    private function priorityOf(ListedHead $head): ?TaskPriority
    {
        $issue = $this->issues->issueOf($head->project, new ChangeId($head->change));

        return null === $issue ? null : $this->work->priorityOf($head->project, $issue);
    }

    // Only of the heads that still come to ask, because the others hold nobody back and each read can reach the forge. A priority that cannot be read is left out, because the one the head was queued with then stands.
    /**
     * @return array<string, TaskPriority>
     */
    private function prioritiesBesides(ListedHead $head, OwnerWaitLines $lines): array
    {
        $asking = array_filter($lines->queuedBesides($head), fn (StandingOwnerWait $queued): bool => $this->heads->willStillAsk($queued->head));
        $priorities = array_map(fn (StandingOwnerWait $queued): ?TaskPriority => $this->priorityOf($queued->head), $asking);

        return array_filter($priorities, static fn (?TaskPriority $priority): bool => $priority instanceof TaskPriority);
    }

    /**
     * @throws OwnerPlaceNotDecided
     */
    private function freeThePlacesOfEndedTasks(ListedHead $head): void
    {
        try {
            $this->pushes->endThoseOfEndedTasks();
        } catch (HeldPushNotRecorded $refused) {
            throw OwnerPlaceNotDecided::notRecorded($head->head, $refused->getMessage());
        }
    }

    // Behind the heads that go first and not only behind a full cap, because a newer head that looks first would otherwise take the place an older one is about to take.
    /**
     * @param array<string, TaskPriority> $others
     *
     * @throws OwnerPlaceNotDecided
     */
    private function takenOrQueued(ListedHead $head, TaskPriority $priority, array $others): bool
    {
        $lines = $this->lines();
        $ahead = array_filter($lines->queuedBefore($lines->joining($head, $priority), $others), $this->heads->willStillAsk(...));

        if ($this->taken($lines) + count($ahead) < $this->cap) {
            $this->record(LedgerEventKind::OwnerPlaceTaken, $head, $priority);

            return true;
        }

        $standing = $lines->of($head);
        if (true !== $standing?->isQueued() || $priority !== $standing->priority) {
            $this->record(LedgerEventKind::OwnerWaitQueued, $head, $priority);
        }

        return false;
    }

    // The places reserved for a request on its way, the heads the owner was asked about and the held pushes that wait for the push approval. The places first, because a request is recorded without the lock: one recorded between the two reads then counts its head twice until the next look, while the other order would miss that head and let one more than the cap wait.
    private function taken(OwnerWaitLines $lines): int
    {
        $reserved = count(array_filter($lines->holdingAPlace(), $this->heads->willStillAsk(...)));

        return $reserved + $this->heads->countWaiting() + $this->pushes->countWaiting();
    }

    /**
     * @throws OwnerPlaceNotDecided
     */
    private function record(LedgerEventKind $kind, ListedHead $head, TaskPriority $priority): void
    {
        $payload = json_encode(['project' => $head->project, 'change' => $head->change, 'head' => $head->head, 'priority' => $priority->value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload));

        if (!$appended->succeeded()) {
            throw OwnerPlaceNotDecided::notRecorded($head->head, (string) $appended->failure);
        }
    }
}
