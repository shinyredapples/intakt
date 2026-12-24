<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Budget\Contract\DrainNotice;
use Intakt\Core\Budget\Contract\OutageNotice;
use Intakt\Core\Budget\Contract\OwnerNotices;
use Intakt\Core\Budget\Contract\OwnerNoticesOfTheDay;
use Intakt\Core\Dashboard\Contract\DashboardServices;
use Intakt\Core\Dashboard\Domain\HandledLine;
use Intakt\Core\Dashboard\Domain\WaitingItem;
use Intakt\Core\Dashboard\Domain\WaitingPage;
use Intakt\Core\Maintainer\Contract\AdvisoryAlerts;
use Intakt\Core\Maintainer\Contract\StalledBlockers;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// One reader for the page's items and panels, so the page shows them from one state.
final readonly class WaitingPageReading
{
    /**
     * @param array<string, string> $statusPages
     */
    public function __construct(
        private OwnerNotices $notices,
        private LedgerHandedOverTasks $handOvers,
        private LedgerReviewPages $pages,
        private ClockInterface $clock,
        #[Autowire(param: DashboardServices::STATUS_PAGES)]
        private array $statusPages,
        private StalledBlockers $stalledBlockers,
        private AdvisoryAlerts $advisoryAlerts,
    ) {
    }

    // One read of the notices for both lists, because a recovery committed between two reads would list one outage as waiting and as handled.
    public function read(): WaitingPage
    {
        $ofToday = $this->notices->waitingAndEndedOnTheDayOf($this->clock->now());

        return new WaitingPage($this->items($ofToday), $this->pages->meanwhileLines(), $this->handledToday($ofToday));
    }

    // Oldest first across all kinds, so the item that waits longest leads the page.
    /**
     * @return list<WaitingItem>
     */
    private function items(OwnerNoticesOfTheDay $ofToday): array
    {
        $items = [
            ...array_map($this->itemOf(...), $ofToday->waitingOldestFirst),
            ...array_map(WaitingItem::ofHandOver(...), $this->handOvers->stillWaiting()),
            ...array_map(WaitingItem::ofStalledBlocker(...), $this->stalledBlockers->standingOldestFirst()),
            ...array_map(WaitingItem::ofAdvisoryBlocker(...), $this->advisoryAlerts->standingOldestFirst()),
        ];
        usort($items, static fn (WaitingItem $one, WaitingItem $other): int => $one->since <=> $other->since);

        return $items;
    }

    private function itemOf(OutageNotice|DrainNotice $notice): WaitingItem
    {
        if ($notice instanceof DrainNotice) {
            return WaitingItem::ofLongDrain($notice);
        }

        return WaitingItem::ofOutage($notice, $this->statusPages[$notice->account->provider->value] ?? null);
    }

    /**
     * @return list<HandledLine>
     */
    private function handledToday(OwnerNoticesOfTheDay $ofToday): array
    {
        return array_map(HandledLine::ofEndedOutage(...), $ofToday->endedNewestFirst);
    }
}
