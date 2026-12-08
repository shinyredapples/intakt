<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\NoticeLongDrain;

use DateTimeImmutable;
use Intakt\Core\Budget\Contract\NoticeLongDrain;
use Intakt\Core\Budget\Contract\OwnerControls;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Plugin\Notifier\Contract\Notice;
use Intakt\Plugin\Notifier\Contract\NoticeKind;
use Intakt\Plugin\Notifier\Contract\Notices;
use Symfony\Component\Clock\ClockInterface;

// A drain left on stops all new work, so one forgotten after a deploy would stall an install with no failure to see.
#[AsCommandHandler(handles: NoticeLongDrain::class)]
final readonly class NoticeLongDrainHandler
{
    public const int AFTER_SECONDS = 2 * 3600;
    private const string PROJECT = 'intakt';

    public function __construct(
        private OwnerControls $controls,
        private Notices $notices,
        private ClockInterface $clock,
    ) {
    }

    public function __invoke(): void
    {
        $since = $this->controls->drainedSince();
        if (!$since instanceof DateTimeImmutable || $this->clock->now()->getTimestamp() - $since->getTimestamp() < self::AFTER_SECONDS) {
            return;
        }

        // The drain's start is the state, so one notice goes out for each drain and a later drain sends its own.
        $this->notices->send(new Notice(NoticeKind::Owner, self::PROJECT, 'drain', $since->format('c'), 'Intakt has been drained for more than two hours: no new work starts. End it with intakt:undrain.'));
    }
}
