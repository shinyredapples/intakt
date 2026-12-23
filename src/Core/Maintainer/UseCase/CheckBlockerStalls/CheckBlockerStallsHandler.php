<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\CheckBlockerStalls;

use Intakt\Core\Lanes\Contract\MarkedBlocker;
use Intakt\Core\Lanes\Contract\MarkedBlockers;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockersChanged;
use Intakt\Core\Maintainer\Infrastructure\LedgerStalledBlockers;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Lock\LockFactory;
use Symfony\Contracts\EventDispatcher\EventDispatcherInterface;
use Throwable;

// In the Maintainer module, because the Maintainer owns the stall check of every blocker, whoever owns the blocker (docs/design/05-architecture/09-maintainer-agent.md).
#[AsCommandHandler(handles: CheckBlockerStalls::class)]
final readonly class CheckBlockerStallsHandler
{
    public const string LOCK = 'maintainer-blocker-stalls';

    public function __construct(
        private MarkedBlockers $marked,
        private BlockerStallReading $reading,
        private LedgerStalledBlockers $stalls,
        private Notices $notices,
        private LockFactory $locks,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private EventDispatcherInterface $events,
    ) {
    }

    // Under one lock taken without waiting, because two checks that both read no standing stall would raise it twice; the one that finds it taken leaves the turn to the other.
    public function __invoke(): void
    {
        $lock = $this->locks->createLock(self::LOCK);

        if (!$lock->acquire()) {
            return;
        }

        try {
            $changed = $this->bringUpToDate();
        } finally {
            $lock->release();
        }

        if ($changed) {
            $this->events->dispatch(new StalledBlockersChanged());
        }
    }

    private function bringUpToDate(): bool
    {
        $standing = $this->stalls->standingOldestFirst();
        $changed = false;

        foreach ($this->marked->headsOfEachChange() as $marks) {
            $shown = array_find($standing, static fn (StalledBlocker $stalled): bool => $stalled->isOf($marks[0]->project, $marks[0]->change));
            $changed = $this->check($marks, $shown) || $changed;
        }

        return $changed;
    }

    // One blocker's failed read must not hide the stall of another; the next check, a minute later, reads it again. Any failure, because a stored round that cannot be read throws no database error.
    /**
     * @param non-empty-list<MarkedBlocker> $marks
     */
    private function check(array $marks, ?StalledBlocker $shown): bool
    {
        try {
            $blocker = $this->reading->listedOf($marks);
            $stalled = $blocker instanceof MarkedBlocker ? $this->reading->of($blocker, $this->clock->now()) : null;

            return $stalled instanceof StalledBlocker ? $this->raised($stalled, $shown) : $shown instanceof StalledBlocker && $this->stalls->end($shown);
        } catch (Throwable $failure) {
            $this->logger->error('Could not check a blocker for a stall.', ['project' => $marks[0]->project, 'change' => $marks[0]->change, 'exception' => $failure]);

            return false;
        }
    }

    // The notice also goes out for a stall that already stands, because a check that died after it recorded the stall sent none; Notices pushes each head and finding once, the finding by its id because two can read alike.
    private function raised(StalledBlocker $stalled, ?StalledBlocker $shown): bool
    {
        $stands = $shown instanceof StalledBlocker && $shown->isTheSameStallAs($stalled);

        if (!$stands && !$this->stalls->raise($stalled)) {
            return false;
        }

        $message = sprintf('Blocker %s of %s is held by an open finding, %s %s', $stalled->name(), $stalled->project, $stalled->finding, $stalled->change);
        $this->notices->send(new Notice(NoticeKind::Owner, $stalled->project, $stalled->name(), $stalled->head.' '.$stalled->findingId, $message));

        return !$stands;
    }
}
