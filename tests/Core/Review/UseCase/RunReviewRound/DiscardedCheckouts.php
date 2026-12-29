<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Intakt\Core\Review\Contract\DiscardQueuedRound;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the checkouts a round gave up, so no test removes a real worktree.
final class DiscardedCheckouts implements MessageBusInterface
{
    /** @var list<DiscardQueuedRound> */
    public array $messages = [];

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        assert($message instanceof DiscardQueuedRound);
        $this->messages[] = $message;

        return new Envelope($message, $stamps);
    }

    /**
     * @return list<string>
     */
    public function rounds(): array
    {
        return array_map(static fn (DiscardQueuedRound $discard): string => $discard->round->roundId, $this->messages);
    }
}
