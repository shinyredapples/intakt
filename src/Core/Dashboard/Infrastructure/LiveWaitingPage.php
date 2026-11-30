<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\OwnerNoticesChanged;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\SharedLockInterface;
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
    ) {
    }

    // Heard only after the Budget module committed the change, so the page read here already holds it.
    #[AsEventListener(event: OwnerNoticesChanged::class)]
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
        $published = null;

        do {
            if (!$this->acquiredOrMarked($lock)) {
                return;
            }

            $published = $this->publishedHolding($lock, $published);
            // Looked at only after the release, because a worker marks the page before it tries the lock again, so a mark made while this one held the lock is seen here.
        } while ($this->marks->hasItem(self::OUT_OF_DATE));
    }

    // Not waiting, because the holder reads the page again when it finds the mark: a worker that finds the lock taken marks the page out of date and tries once more, so either it holds the lock or the holder has not yet looked for the mark.
    private function acquiredOrMarked(SharedLockInterface $lock): bool
    {
        if ($lock->acquire(false)) {
            return true;
        }

        $mark = $this->marks->getItem(self::OUT_OF_DATE);
        $this->marks->save($mark->set(true));

        return $lock->acquire(false);
    }

    private function publishedHolding(SharedLockInterface $lock, ?string $published): ?string
    {
        try {
            $this->marks->deleteItem(self::OUT_OF_DATE);

            return $this->publishedOnce($published);
            // Boundary: logs a failed page and goes on, because a mark made meanwhile asks this holder for another try, and it alone may make it.
        } catch (Throwable $failure) {
            $this->logger->warning(self::NOT_PUBLISHED, ['exception' => $failure]);

            return $published;
        } finally {
            $lock->release();
        }
    }

    private function publishedOnce(?string $published): string
    {
        $page = $this->reading->read();
        $signature = $this->signatureOf($page);

        if ($signature !== $published) {
            $this->updates->publish(new LiveEvent(DashboardTopics::WAITING, $this->streamOf($page)));
        }

        return $signature;
    }

    // The pages are compared, not the rendered streams, because a stream carries the times waited and run, which move with the clock while the page stays the same.
    private function signatureOf(WaitingPage $page): string
    {
        return serialize($page);
    }

    private function streamOf(WaitingPage $page): string
    {
        return $this->twig->render(self::TEMPLATE, ['page' => $page, 'now' => $this->clock->now()]);
    }
}
