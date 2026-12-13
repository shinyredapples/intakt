<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\ReplayDay;

use Closure;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Budget\Contract\AccountPicks;
use Intakt\Core\Budget\Contract\BudgetServices;
use Intakt\Core\Budget\Domain\BudgetGuard;
use Intakt\Core\Budget\Domain\CeilingOverrides;
use Intakt\Core\Budget\Domain\CeilingStartGuard;
use Intakt\Core\Budget\Domain\MeasuredRoomRanking;
use Intakt\Core\Budget\Domain\OutageWatch;
use Intakt\Core\Budget\Domain\UsageReadingsStayedAway;
use Intakt\Core\Budget\Infrastructure\AccountReadingLock;
use Intakt\Core\Budget\Infrastructure\DoctrineHolds;
use Intakt\Core\Budget\Infrastructure\DoctrineMeasuredUse;
use Intakt\Core\Budget\Infrastructure\DoctrineOutageNotices;
use Intakt\Core\Watchdog\Contract\Halts;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Rolled back, so a replay shows what the guard would decide without leaving a reading, a hold or a notice on the install.
final readonly class RolledBackReplay
{
    /**
     * @param array<string, float> $ceilings
     */
    public function __construct(
        private EntityManagerInterface $entities,
        private LockFactory $locks,
        #[Autowire(param: BudgetServices::CEILINGS)]
        private array $ceilings,
        private Halts $halts,
        // Never written to, because DayReplay only ranks and never records, so a replay leaves no pick on the install.
        private AccountPicks $picks,
        // The owner's stored overrides, read at the scripted clock, so a replay shows an override in force and the configured ceiling again from its expiry.
        private CeilingOverrides $overrides,
        // The configured pool, so a replay paces the week over the same accounts the live guard does.
        private EnabledAccounts $pool,
    ) {
    }

    /**
     * @param non-empty-list<ScriptedStep> $steps
     * @param Closure(string): void        $print
     *
     * @throws ScriptLineNotUnderstood
     */
    public function replay(array $steps, LoggerInterface $logger, Closure $print): void
    {
        $clock = new MockClock($steps[0]->at);
        $day = $this->dayReplayOn($clock, $logger);
        $connection = $this->entities->getConnection();
        $connection->beginTransaction();

        try {
            foreach ($steps as $step) {
                $this->advance($clock, $step);
                $print($step->line.': '.$day->play($step));
            }
        } finally {
            $connection->rollBack();
            $this->entities->clear();
        }
    }

    private function dayReplayOn(MockClock $clock, LoggerInterface $logger): DayReplay
    {
        $events = new EventDispatcher();
        // Its own store, because the replay holds the database's write lock until it rolls back and must not wait on another worker's account lock, which that worker's reading would in turn wait on; nothing a replay writes is shared.
        $accountLock = new AccountReadingLock(new LockFactory(new InMemoryStore()));
        $measured = new DoctrineMeasuredUse($this->entities, $clock, $events, $accountLock);
        $holds = new DoctrineHolds($this->entities, $clock);
        $events->addListener(UsageReadingsStayedAway::class, new DoctrineOutageNotices($this->entities, $this->locks, $logger, $accountLock, $events)->noticeOnce(...));
        $ceilings = new CeilingStartGuard($measured, $clock, $this->ceilings, $this->overrides, $this->pool);
        $guard = new BudgetGuard($holds, $ceilings, new OutageWatch($measured, $clock, $events), $this->halts, new OnlineThroughTheReplay());

        return new DayReplay($measured, $holds, $guard, new MeasuredRoomRanking($holds, $ceilings, $this->picks, $clock));
    }

    // The clock never steps back, so a reading's age and every reset are what the day would have shown.
    private function advance(MockClock $clock, ScriptedStep $step): void
    {
        $seconds = $step->at->getTimestamp() - $clock->now()->getTimestamp();
        if ($seconds < 0) {
            throw ScriptLineNotUnderstood::because($step->line, 'the steps must be in time order');
        }

        $clock->sleep($seconds);
    }
}
