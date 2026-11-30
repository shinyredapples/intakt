<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\MarkVerdictsStale;

use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\StartReviewAtHead;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// Opens the re-review a rejection asks for as a stored round, and keeps the withdrawals asked for again, so a test sees whether a re-review opened during a withdrawal is withdrawn too.
final class ReReviewOpenings implements MessageBusInterface
{
    public ?string $opened = null;

    /** @var list<MarkVerdictsStale> */
    public array $withdrawals = [];

    public function __construct(private readonly RoundFixture $fixture)
    {
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($message instanceof StartReviewAtHead) {
            $this->opened = $this->fixture->startAtHead($message->start->round->change, $message->head->hash);
        }

        if ($message instanceof MarkVerdictsStale) {
            $this->withdrawals[] = $message;
        }

        return new Envelope($message);
    }
}
