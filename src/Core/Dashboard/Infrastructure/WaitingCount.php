<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Closure;
use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Dashboard\Domain\HandOverItem;
use Intakt\Core\Maintainer\Contract\AdvisoryAlert;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Psr\Log\LoggerInterface;
use Throwable;
use Twig\Attribute\AsTwigFunction;

// The You item of the shell counts what the You page lists, so the badge and the page never disagree.
final readonly class WaitingCount
{
    public function __construct(
        private OwnerNotices $notices,
        private LoggerInterface $logger,
        private LedgerHandedOverTasks $handOvers,
        private StalledBlockers $stalls,
        private AdvisoryAlerts $alerts,
    ) {
    }

    #[AsTwigFunction('waiting_count')]
    public function now(): int
    {
        return count($this->stillRunningOldestFirst()) + count($this->handedOver()) + count($this->stalledBlockers()) + count($this->advisoryAlerts());
    }

    /**
     * @return list<OutageNotice|DrainNotice>
     */
    public function stillRunningOldestFirst(): array
    {
        return $this->readOrNone($this->notices->stillRunningOldestFirst(...), 'The You item shows no count, because the owner notices could not be read.');
    }

    /**
     * @return list<HandOverItem>
     */
    public function handedOver(): array
    {
        return $this->readOrNone($this->handOvers->stillWaiting(...), 'The You item counts no hand-over, because the ledger could not be read.');
    }

    /**
     * @return list<StalledBlocker>
     */
    public function stalledBlockers(): array
    {
        return $this->readOrNone($this->stalls->standingOldestFirst(...), 'The You item counts no stalled blocker, because the ledger could not be read.');
    }

    /**
     * @return list<AdvisoryAlert>
     */
    public function advisoryAlerts(): array
    {
        return $this->readOrNone($this->alerts->standingOldestFirst(...), 'The You item counts no advisory blocker, because the ledger could not be read.');
    }

    /**
     * @template T of object
     *
     * @param Closure(): list<T> $read
     *
     * @return list<T>
     */
    private function readOrNone(Closure $read, string $warning): array
    {
        try {
            return $read();
            // Boundary: logs an unreadable store and shows nothing of its kind waiting, because every page carries the shell and one hint must not take them all down.
        } catch (Throwable $failure) {
            $this->logger->warning($warning, ['exception' => $failure]);

            return [];
        }
    }
}
