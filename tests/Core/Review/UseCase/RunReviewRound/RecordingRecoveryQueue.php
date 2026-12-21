<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Every message a recovery queues, unwrapped, so a test reads what was asked for without delivering it.
final class RecordingRecoveryQueue implements MessageBusInterface
{
    /** @var list<object> */
    public array $queued = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $envelope = Envelope::wrap($message, $stamps);
        $this->queued[] = $envelope->getMessage();

        return $envelope;
    }
}
