<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\CheckBlockerStalls;

use Intakt\Core\Lanes\Contract\MarkedBlockers;
use Intakt\Core\Lanes\Contract\MarkedHeads;
use Intakt\Core\Maintainer\Contract\HeldBy;
use Intakt\Core\Maintainer\Contract\StalledBlocker;
use Intakt\Core\Maintainer\Contract\StalledBlockersChanged;
use Intakt\Core\Maintainer\Contract\StallHold;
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

        foreach ($this->marked->headsOfEachChange() as $marked) {
            $shown = array_find($standing, static fn (StalledBlocker $stalled): bool => $stalled->isOf($marked->project, $marked->change));
            $changed = $this->check($marked, $shown) || $changed;
        }

        return $changed;
    }

    // One blocker's failed read must not hide the stall of another; the next check, a minute later, reads it again.
    private function check(MarkedHeads $marked, ?StalledBlocker $shown): bool
    {
        try {
            $stalled = $this->reading->of($marked, $this->clock->now());

            return $stalled instanceof StalledBlocker ? $this->raised($stalled, $shown) : $shown instanceof StalledBlocker && $this->stalls->end($shown);
            // Boundary: logs any failure to read one blocker, a stored round that does not read included, so the blockers after it are still checked.
        } catch (Throwable $failure) {
            $this->logger->error('Could not check a blocker for a stall.', ['project' => $marked->project, 'change' => $marked->change, 'exception' => $failure]);

            return false;
        }
    }

    // The notice also goes out for a stall that already stands, because a check that died after it recorded the stall sent none; Notices pushes each head and hold once.
    private function raised(StalledBlocker $stalled, ?StalledBlocker $shown): bool
    {
        $stands = $shown instanceof StalledBlocker && $shown->isTheSameStallAs($stalled);

        if (!$stands && !$this->stalls->raise($stalled)) {
            return false;
        }

        $message = sprintf('Blocker %s of %s is held by %s %s', $stalled->name(), $stalled->project, $this->inWords($stalled->hold), $stalled->change);
        $this->notices->send(new Notice(NoticeKind::Owner, $stalled->project, $stalled->name(), $this->stateOf($stalled), $message));

        return !$stands;
    }

    private function inWords(StallHold $hold): string
    {
        return match ($hold->by) {
            HeldBy::Finding => 'an open finding, '.$hold->finding,
            HeldBy::MissingApproval => 'a missing approval',
            HeldBy::RedCheck => 'a red check',
        };
    }

    // A finding by its id, because two can read alike. The other holds come before the head and a finding's id after it, because a reviewer chose that id and could spell another hold.
    private function stateOf(StalledBlocker $stalled): string
    {
        return HeldBy::Finding === $stalled->hold->by ? $stalled->head.' '.$stalled->hold->findingId : $stalled->hold->by->value.' '.$stalled->head;
    }
}
