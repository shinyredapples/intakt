<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\MarkVerdictsStale;

use Intakt\Core\Platform\Contract\AsCommandHandler;
use Intakt\Core\Review\Contract\MarkVerdictsStale;
use Intakt\Core\Review\Contract\WithdrawalCause;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishVerdict;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Uid\Uuid;

// Written under the round's row lock, because a reviewer's worker stores its verdict on the same round at the same time.
#[AsCommandHandler]
final readonly class MarkVerdictsStaleHandler
{
    public function __construct(
        private ReviewRounds $rounds,
        private MessageBusInterface $commands,
    ) {
    }

    public function __invoke(MarkVerdictsStale $command): void
    {
        $round = $this->rounds->stored($command->roundId);

        // The round before its later rounds are listed, because a re-review opened before the mark is then in the list, and one opened after it finds the round marked and asks for this withdrawal again.
        $marked = [$round->id()];
        $this->mark($round->id(), $command->cause);

        foreach ($this->rounds->laterOnItsHead($round) as $later) {
            $this->mark($later, $command->cause);
            $marked[] = $later;
        }

        // Published only after every round is marked, because a publish that throws must not leave a later round on the head counting while the watcher waits to retry.
        foreach ($marked as $markedRound) {
            // Published again after every mark, also one already made, because the round's approval may already stand on the forge, and the watcher keeps a head due until both succeed, so its next tick marks the round again.
            $this->commands->dispatch(new PublishVerdict($markedRound->toRfc4122()));
        }
    }

    private function mark(Uuid $round, WithdrawalCause $cause): void
    {
        $this->rounds->withLockedRound($round, static function (ReviewRound $locked) use ($cause): void {
            $locked->markVerdictsStale($cause);
        });
    }
}
