<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\LimitOwnerWaits;

use Intakt\Core\Build\Contract\IssueOfChange;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Review\Contract\HeldPush;
use Intakt\Core\Review\Contract\HeldPushNotRecorded;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Core\Review\Domain\OwnerWaitCapMustBePositive;
use Intakt\Core\Review\Domain\OwnerWaitLines;
use Intakt\Core\Review\Domain\QueuedRequest;
use Intakt\Core\Review\Domain\StandingOwnerWait;
use Intakt\Core\Watcher\Contract\ListedHead;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\WorkSource\Contract\OwnerQueueTasks;
use Intakt\Plugin\WorkSource\Contract\TaskPriority;
use Intakt\Plugin\WorkSource\Contract\WorkSource;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;

// The few places of heads and held pushes that wait for the owner, shared by every project of the install, because the owner reads one queue. The count and the reservation under one lock, because two workers that both read the last free place would both ask; the lines that only free something need none, because a count that misses them is too high and never too low: docs/design/05-architecture/08-merge.md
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

    // False once the request stands in the queue instead. The priorities read before the lock, because the read can reach the forge, and anew at each try for every queued request, because the owner may change one while it is queued and has not looked again.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function take(ListedHead|HeldPush $waiting): bool
    {
        $request = new QueuedRequest($waiting);
        $lines = $this->lines();
        $before = $lines->of($request);
        if (true === $before?->holdsAPlace()) {
            return true;
        }

        // Read the standing pushes before the tasks, because a listing taken earlier might call a new push's task closed.
        $tasks = $this->work->forOwnerQueue();
        $this->forgetTheEndedTasks($request, $lines, $tasks);
        $priority = $this->priorityOf($request, $tasks) ?? $before->priority ?? TaskPriority::Normal;
        $others = $this->prioritiesBesides($request, $lines, $tasks);
        $lock = $this->locks->createLock(self::LOCK);
        if (!$lock->acquire()) {
            throw OwnerPlaceNotDecided::whileAnotherHeadIsDecided();
        }

        try {
            return $this->tookItMeanwhile($request, $lines) || $this->takenOrQueued($request, $priority, $others);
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
        $standing = $this->lines()->of(new QueuedRequest($head));
        if (true === $standing?->holdsAPlace()) {
            $this->record(LedgerEventKind::OwnerPlaceReturned, $standing->request, $standing->priority);
        }
    }

    // Nothing for a head that neither waits nor holds a place, so a caller need not know which.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function leave(ListedHead $head): void
    {
        $standing = $this->lines()->of(new QueuedRequest($head));
        if ($standing instanceof StandingOwnerWait) {
            $this->record(LedgerEventKind::OwnerWaitEnded, $standing->request, $standing->priority);
        }
    }

    // The queue alone, because a push the owner was asked about gives its place back with the end of its wait. Whichever commit it names, because the queued one may be a revision the task no longer holds.
    /**
     * @throws OwnerPlaceNotDecided
     */
    public function leaveQueue(HeldPush $push): void
    {
        $queued = $this->lines()->queuedInPlaceOf(new QueuedRequest($push));
        if ($queued instanceof StandingOwnerWait) {
            $this->record(LedgerEventKind::OwnerWaitEnded, $queued->request, $queued->priority);
        }
    }

    // Whether a build of this task that ends with the owner would find no place left. Its own push counts neither waiting nor queued, because the revised one takes it over. The other queued requests count, because a place that frees is theirs before a new one's. Without the lock, because it reserves nothing: a place taken meanwhile only makes the request of that build queue.
    public function areFullFor(string $project, int $issue): bool
    {
        // Without a commit, because a queued push is found by its task alone.
        $push = new HeldPush($project, $issue, '');
        $own = new QueuedRequest($push);

        try {
            $this->forgetTheEndedTasks($own, $this->lines(), $this->work->forOwnerQueue());
        } catch (OwnerPlaceNotDecided) {
            // Nothing to do, because the count is then too high and never too low, and the next look ends the wait.
        }

        $lines = $this->lines();
        $asking = array_filter($lines->queuedBesides($own), fn (StandingOwnerWait $queued): bool => $this->willStillAsk($queued->request));

        return $this->taken($lines, $push) + count($asking) >= $this->cap;
    }

    private function lines(): OwnerWaitLines
    {
        return new OwnerWaitLines($this->ledger->readOfKinds(...OwnerWaitLines::KINDS));
    }

    // The pushes that hold a place and the queued ones, because no run looks at either again once the task ended.
    /**
     * @throws OwnerPlaceNotDecided
     */
    private function forgetTheEndedTasks(QueuedRequest $request, OwnerWaitLines $lines, OwnerQueueTasks $tasks): void
    {
        try {
            $this->pushes->endThoseOfEndedTasks($tasks);
        } catch (HeldPushNotRecorded $refused) {
            throw OwnerPlaceNotDecided::notRecorded($request->commit(), $refused->getMessage());
        }

        foreach ($lines->queuedBesides($request) as $queued) {
            // Of the pushes alone, because a head of an ended task is no longer listed.
            if ($queued->request->about instanceof HeldPush && $this->pushes->isOfAnEndedTask($queued->request->about, $tasks)) {
                $this->record(LedgerEventKind::OwnerWaitEnded, $queued->request, $queued->priority);
            }
        }
    }

    // The task's own priority and never a label of the pull request, because only a task's label is checked for who set it. Null for a pull request no task stands behind and for a task that cannot be read now.
    private function priorityOf(QueuedRequest $request, OwnerQueueTasks $tasks): ?TaskPriority
    {
        $about = $request->about;
        $issue = $about instanceof HeldPush ? $about->issue : $this->issues->issueOf($about->project, new ChangeId($about->change));

        return null === $issue ? null : $tasks->priorityOf($about->project, $issue);
    }

    // Only of the requests that still come to ask, because the others hold nobody back and each read can reach the forge. A priority that cannot be read is left out, because the one the request was queued with then stands.
    /**
     * @return array<string, TaskPriority>
     */
    private function prioritiesBesides(QueuedRequest $request, OwnerWaitLines $lines, OwnerQueueTasks $tasks): array
    {
        $asking = array_filter($lines->queuedBesides($request), fn (StandingOwnerWait $queued): bool => $this->willStillAsk($queued->request));
        $priorities = array_map(fn (StandingOwnerWait $queued): ?TaskPriority => $this->priorityOf($queued->request, $tasks), $asking);

        return array_filter($priorities, static fn (?TaskPriority $priority): bool => $priority instanceof TaskPriority);
    }

    private function willStillAsk(QueuedRequest $request): bool
    {
        return $request->about instanceof HeldPush ? $this->pushes->isWaiting($request->about) : $this->heads->willStillAsk($request->about);
    }

    // Read anew under the lock, because another worker can decide during the reads before it: the same request would then wait behind its own place, and an older commit would end the wait of the newer one that replaced it.
    /**
     * @throws OwnerPlaceNotDecided
     */
    private function tookItMeanwhile(QueuedRequest $request, OwnerWaitLines $before): bool
    {
        $now = $this->lines();
        if ($now->changedSince($before, $request)) {
            throw OwnerPlaceNotDecided::changedMeanwhile($request->commit());
        }

        return true === $now->of($request)?->holdsAPlace();
    }

    // Behind the requests that go first and not only behind a full cap, because a newer one that looks first would otherwise take the place an older one is about to take.
    /**
     * @param array<string, TaskPriority> $others
     *
     * @throws OwnerPlaceNotDecided
     */
    private function takenOrQueued(QueuedRequest $request, TaskPriority $priority, array $others): bool
    {
        $this->giveBackTheEarlierCommitsPlace($request);
        $lines = $this->lines();
        $ahead = array_filter($lines->queuedBefore($lines->joining($request, $priority), $others), $this->willStillAsk(...));

        if ($this->taken($lines) + count($ahead) < $this->cap) {
            $this->reserve($request, $priority);

            return true;
        }

        $standing = $lines->of($request);
        if (true !== $standing?->isQueued() || $priority !== $standing->priority) {
            $this->record(LedgerEventKind::OwnerWaitQueued, $request, $priority);
        }

        return false;
    }

    // Under the lock, because an ask that finds the lock held would otherwise lose the place without having joined the queue.
    /**
     * @throws OwnerPlaceNotDecided
     */
    private function giveBackTheEarlierCommitsPlace(QueuedRequest $request): void
    {
        if (!$request->about instanceof HeldPush) {
            return;
        }

        try {
            $this->pushes->endTheEarlierWaitOf($request->about);
        } catch (HeldPushNotRecorded $refused) {
            throw OwnerPlaceNotDecided::withoutTheWait($refused);
        }
    }

    // The places reserved for a request on its way, the heads the owner was asked about and the held pushes that wait for the push approval. The places first, because a request is recorded without the lock: one recorded between the two reads then counts its head twice until the next look, while the other order would miss that head and let one more than the cap wait.
    private function taken(OwnerWaitLines $lines, ?HeldPush $besides = null): int
    {
        $reserved = count(array_filter($lines->headsHoldingAPlace(), $this->heads->willStillAsk(...)));

        return $reserved + $this->heads->countWaiting() + $this->pushes->countWaiting($besides);
    }

    /**
     * @throws OwnerPlaceNotDecided
     */
    private function reserve(QueuedRequest $request, TaskPriority $priority): void
    {
        if (!$request->about instanceof HeldPush) {
            $this->record(LedgerEventKind::OwnerPlaceTaken, $request, $priority);

            return;
        }

        try {
            $this->pushes->begin($request->about);
        } catch (HeldPushNotRecorded $refused) {
            throw OwnerPlaceNotDecided::withoutTheWait($refused);
        }
    }

    /**
     * @throws OwnerPlaceNotDecided
     */
    private function record(LedgerEventKind $kind, QueuedRequest $request, TaskPriority $priority): void
    {
        $payload = json_encode([...$request->fields(), 'priority' => $priority->value], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
        $appended = $this->ledger->append(new LedgerEvent($kind, $payload));

        if (!$appended->succeeded()) {
            throw OwnerPlaceNotDecided::notRecorded($request->commit(), (string) $appended->failure);
        }
    }
}
