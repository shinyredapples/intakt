<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Dashboard\Domain\HandOverItem;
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
    ) {
    }

    #[AsTwigFunction('waiting_count')]
    public function now(): int
    {
        return count($this->stillRunningOldestFirst()) + count($this->handedOver());
    }

    /**
     * @return list<OutageNotice|DrainNotice>
     */
    public function stillRunningOldestFirst(): array
    {
        try {
            return $this->notices->stillRunningOldestFirst();
            // Boundary: logs an unreadable notice store and shows nothing waiting, because every page carries the shell and one hint must not take them all down.
        } catch (Throwable $failure) {
            $this->logger->warning('The You item shows no count, because the owner notices could not be read.', ['exception' => $failure]);

            return [];
        }
    }

    /**
     * @return list<HandOverItem>
     */
    public function handedOver(): array
    {
        try {
            return $this->handOvers->stillWaiting();
            // Boundary: logs an unreadable ledger and shows no hand-over waiting, because every page carries the shell and one hint must not take them all down.
        } catch (Throwable $failure) {
            $this->logger->warning('The You item counts no hand-over, because the ledger could not be read.', ['exception' => $failure]);

            return [];
        }
    }
}
