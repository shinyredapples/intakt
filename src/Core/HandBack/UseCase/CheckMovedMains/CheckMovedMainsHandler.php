<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\CheckMovedMains;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\ReviewServices;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Lock\LockFactory;
use Throwable;

// Keeps the gates cache at main without anyone running intakt:check:main, because every later check starts from it.
#[AsCommandHandler(handles: CheckMovedMains::class)]
final readonly class CheckMovedMainsHandler
{
    private const string LOCK = 'intakt-moved-mains';

    /**
     * @param array<array-key, string> $images
     */
    public function __construct(
        // The review job's image, because it is the project image with the job tools, and a project that names one has chosen jobs.
        #[Autowire(param: ReviewServices::JOB_IMAGES)]
        private array $images,
        private MovedMainCheck $check,
        private LockFactory $locks,
        private LoggerInterface $logger,
    ) {
    }

    // Tried without waiting, because the queue can hand the message out again while its check still runs, and the next look asks again anyway.
    public function __invoke(): void
    {
        $lock = $this->locks->createLock(self::LOCK, ttl: null);

        if (!$lock->acquire(blocking: false)) {
            return;
        }

        try {
            foreach ($this->images as $project => $image) {
                // Cast, because PHP keeps the name of a project called "2048" as an integer key.
                $this->check((string) $project, $image);
            }
        } finally {
            $lock->release();
        }
    }

    private function check(string $project, string $image): void
    {
        try {
            $this->check->run($project, $image);
        }
        // Boundary: one project's look at main, whatever it threw, because the other projects must still be checked; it costs only a warm start, and the next look tries again.
        catch (Throwable $failure) {
            $this->logger->warning('Could not check the head of main of project "{project}" for the gates cache: {reason}', ['project' => $project, 'reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }
}
