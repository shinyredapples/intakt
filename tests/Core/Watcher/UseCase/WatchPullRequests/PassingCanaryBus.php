<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Core\Review\Contract\ProbeOutcome;
use Intakt\Core\Watcher\UseCase\WatchPullRequests\ProbeCanaries;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;

// Every canary passes, so the tests whose subject is another step of the boot gate record no probe line.
final class PassingCanaryBus implements MessageBusInterface
{
    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        return new Envelope($message, [new HandledStamp(ProbeOutcome::ran(0, ProbeCanaries::KNOWN_LINE."\nexit code: 0\n"), 'handler')]);
    }
}
