<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardServices;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\Event\AbstractWorkerMessageEvent;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Event\WorkerMessageHandledEvent;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

// Pushed by the scheduler's consumer after a message and on its idle loop, because that consumer runs whether or not a review runs or a project is watched, so a forge outage or a repaired login reaches an open page while reviews are idle; the review workers never pay the reading, so it never holds up a round.
final readonly class HealthWorkerUpdates
{
    // A prefix, because Symfony names the transport of each schedule "scheduler_" and the schedule's name.
    private const string SCHEDULER = 'scheduler_';
    private const string KEY = 'health-pushed';
    private const string LOCK = 'dashboard.health-push';
    // As long as the forge verdict is kept, so a push at most once a minute across every consumer still carries each new forge check.
    private const int SECONDS = 60;

    public function __construct(
        private LiveHealth $health,
        #[Autowire(service: DashboardServices::HEALTH_PUSHES)]
        private CacheItemPoolInterface $pushes,
        private LockFactory $locks,
    ) {
    }

    // Also after a failed message, because a tick that failed on the forge is the moment the forge piece breaks.
    #[AsEventListener(WorkerMessageHandledEvent::class)]
    #[AsEventListener(WorkerMessageFailedEvent::class)]
    public function afterMessage(AbstractWorkerMessageEvent $event): void
    {
        if (str_starts_with($event->getReceiverName(), self::SCHEDULER)) {
            $this->pushedOnce();
        }
    }

    // Also on each idle loop, because with no project watched the watcher's schedule holds no tick and retention comes only every ten minutes, while Health is open before any project is set up.
    #[AsEventListener(WorkerRunningEvent::class)]
    public function whileRunning(WorkerRunningEvent $event): void
    {
        if (array_any($event->getWorker()->getMetadata()->getTransportNames(), static fn (mixed $name): bool => is_string($name) && str_starts_with($name, self::SCHEDULER))) {
            $this->pushedOnce();
        }
    }

    // Looked at before the lock is tried, because the idle loop asks about every second and almost always finds the minute's push made.
    private function pushedOnce(): void
    {
        if ($this->pushes->hasItem(self::KEY)) {
            return;
        }

        $lock = $this->locks->createLock(self::LOCK);
        if (!$lock->acquire(false)) {
            return;
        }

        try {
            $this->pushedUnlessRecent();
        } finally {
            $lock->release();
        }
    }

    private function pushedUnlessRecent(): void
    {
        $pushed = $this->pushes->getItem(self::KEY);
        if ($pushed->isHit()) {
            return;
        }

        $this->health->publishLatest();
        $this->pushes->save($pushed->set(true)->expiresAfter(self::SECONDS));
    }
}
