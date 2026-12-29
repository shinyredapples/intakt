<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\OwnerNoticesChanged;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Intakt\Core\Dashboard\UseCase\PublishWaitingPage\PublishWaitingPage;
use Intakt\Core\Maintainer\Contract\AdvisoryAlertsChanged;
use Intakt\Core\Maintainer\Contract\StalledBlockersChanged;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
use Symfony\Component\Messenger\MessageBusInterface;
use Throwable;
use Twig\Environment;

// One worker at a time reads the Waiting on you page and publishes it, because two that read and published unordered could leave an ended notice on an open page.
final readonly class LiveWaitingPage
{
    public const string TEMPLATE = 'dashboard/stream/waiting_page.stream.html.twig';

    // One for the install, because every notice and every round changes the same page on the same topic.
    private const string LOCK = 'dashboard-waiting-page';

    // Set by a worker that found the lock taken, so the holder publishes once more after it lets go, also when its own render failed.
    private const string OUT_OF_DATE = 'waiting-page-out-of-date';

    // Five seconds in all, because a push takes far less, and the caller may be a start that must not wait long.
    private const int TRIES = 50;
    private const float PAUSE_SECONDS = 0.1;

    private const int PASSES = 3;

    private const string NOT_PUBLISHED = 'The Waiting on you page was not published.';

    public function __construct(
        private WaitingPageReading $reading,
        private Environment $twig,
        private LiveUpdates $updates,
        private LockFactory $locks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        #[Autowire(service: DashboardServices::WAITING_PAGES)]
        private CacheItemPoolInterface $marks,
        private MessageBusInterface $commands,
    ) {
    }

    // Heard only after the Budget or the Maintainer module committed the change, so the page read here already holds it.
    #[AsEventListener(event: OwnerNoticesChanged::class)]
    #[AsEventListener(event: StalledBlockersChanged::class)]
    #[AsEventListener(event: AdvisoryAlertsChanged::class)]
    public function publishTheWaitingPage(): void
    {
        try {
            $this->publishedInTurn();
            // Boundary: logs a failed page and swallows it, because the page is a view and must never fail a reading or a round that changed it.
        } catch (Throwable $failure) {
            $this->logger->warning(self::NOT_PUBLISHED, ['exception' => $failure]);
        }
    }

    private function publishedInTurn(): void
    {
        $lock = $this->locks->createLock(self::LOCK);

        for ($pass = 0; $pass < self::PASSES; ++$pass) {
            if (!$this->acquiredOrMarked($lock)) {
                return;
            }

            // Looked at only after the release, because a worker marks the page before it tries the lock again, so a mark made while this one held the lock is seen here; never after a mark that could not be deleted, because that mark would keep the page being published for good.
            if (!$this->publishedHolding($lock) || !$this->marks->hasItem(self::OUT_OF_DATE)) {
                return;
            }
        }

        // To a queue worker, because the caller may be a start, which a page that keeps changing must not hold up.
        $this->commands->dispatch(new PublishWaitingPage());
    }

    // Tried without waiting first, because the holder reads the page again when it finds the mark: a worker that finds the lock taken marks the page out of date and tries once more, so either it holds the lock or the holder has not yet looked for the mark.
    private function acquiredOrMarked(SharedLockInterface $lock): bool
    {
        if ($lock->acquire(false)) {
            return true;
        }

        return $this->marked() ? $lock->acquire(false) : $this->acquiredOrPublished($lock);
    }

    private function marked(): bool
    {
        $exception = null;

        try {
            if ($this->marks->save($this->marks->getItem(self::OUT_OF_DATE)->set(true))) {
                return true;
            }
            // Boundary: logs a mark that cannot be saved and goes on, because this worker then publishes the page itself.
        } catch (Throwable $failure) {
            $exception = $failure;
        }

        $this->logger->warning('The mark of an out-of-date Waiting on you page could not be saved.', ['exception' => $exception]);

        return false;
    }

    // With no mark the holder never learns of the change, so this worker waits its turn; past the wait it publishes without the lock, because an update out of turn is better than one lost, though a holder that finishes later can leave its older page until the next change or a reload. Bounded, because the caller may be a start that a slow hub must not hold up for long.
    private function acquiredOrPublished(SharedLockInterface $lock): bool
    {
        for ($try = 0; $try < self::TRIES; ++$try) {
            if ($lock->acquire(false)) {
                return true;
            }

            $this->clock->sleep(self::PAUSE_SECONDS);
        }

        // Once more, because the holder may have let go during the last pause.
        if ($lock->acquire(false)) {
            return true;
        }

        $this->publishOutOfTurn();

        return false;
    }

    // Read again after each push, and tried again after one the hub refused, because a change that came during it may have reached the open pages first, and this push would then have put the older page back; bounded, because a page that keeps changing is pushed by the workers that change it.
    private function publishOutOfTurn(): void
    {
        $published = null;
        for ($pass = 0; $pass < self::PASSES; ++$pass) {
            $stream = $this->streamOf($this->reading->read());
            if ($stream === $published) {
                return;
            }

            if ($this->updates->publish(new LiveEvent(DashboardTopics::WAITING, $stream))) {
                $published = $stream;
            }
        }
    }

    private function publishedHolding(SharedLockInterface $lock): bool
    {
        $cleared = false;

        try {
            $cleared = $this->markCleared();
            $this->publishThePage();
            // Boundary: logs a failed page and goes on, because a mark made meanwhile asks this holder for another try, and it alone may make it.
        } catch (Throwable $failure) {
            $this->logger->warning(self::NOT_PUBLISHED, ['exception' => $failure]);
        } finally {
            $lock->release();
        }

        return $cleared;
    }

    private function markCleared(): bool
    {
        $exception = null;

        try {
            if ($this->marks->deleteItem(self::OUT_OF_DATE)) {
                return true;
            }
            // Boundary: logs a mark that cannot be deleted and goes on, because the push itself matters more than the mark.
        } catch (Throwable $failure) {
            $exception = $failure;
        }

        $this->logger->warning('The mark of an out-of-date Waiting on you page could not be deleted.', ['exception' => $exception]);

        return false;
    }

    // Pushed on every pass and never compared with an earlier push, because another worker may have pushed a newer page while the lock was free, or the hub may have refused the last one; a repeat is cheaper than a page left stale.
    private function publishThePage(): void
    {
        $this->updates->publish(new LiveEvent(DashboardTopics::WAITING, $this->streamOf($this->reading->read())));
    }

    private function streamOf(WaitingPage $page): string
    {
        return $this->twig->render(self::TEMPLATE, ['page' => $page, 'now' => $this->clock->now()]);
    }
}
