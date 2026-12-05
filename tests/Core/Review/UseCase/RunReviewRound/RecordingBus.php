<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\RoundOpened;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

// The announcements apart from the reviewer messages, so a test delivers the reviewers by their index.
final class RecordingBus implements MessageBusInterface
{
    /** @var list<ReviewWithReviewer> */
    public array $messages = [];

    /** @var list<RoundOpened> */
    public array $announced = [];

    /** @var list<object> */
    public array $dispatched = [];

    // In milliseconds per reviewer message, because a test must tell a reviewer queued again to wait from one its round queued at once.
    /** @var list<?int> */
    public array $delays = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->dispatched[] = $message;

        if ($message instanceof RoundOpened) {
            $this->announced[] = $message;

            return new Envelope($message, $stamps);
        }

        assert($message instanceof ReviewWithReviewer);
        $this->messages[] = $message;
        $this->delays[] = array_first(array_filter($stamps, static fn (object $stamp): bool => $stamp instanceof DelayStamp))?->getDelay();

        return new Envelope($message, $stamps);
    }
}
