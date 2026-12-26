<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Review\Contract\BootHandOverRecovery;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Watcher\Contract\HandedBackBoot;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\PublishedAnswers;
use Symfony\Component\Messenger\MessageBusInterface;

// Only schedules, and only after reading the forge, so a head that shows its comment and status costs a read and no queue entry; the delivery decides again under the publication lock, so what this pass saw may be stale without a wrong write.
final readonly class RecoverBootHandOver implements BootHandOverRecovery
{
    public function __construct(
        private PublishedReviews $published,
        private BootHandOvers $handOvers,
        private BootHandOverAnswer $answer,
        private PublishedAnswers $shown,
        private MessageBusInterface $commands,
    ) {
    }

    // The mode last of the ledger reads, because it reads the ledger too in a live project and nearly no head is handed back.
    public function recoverFor(string $project, OpenChange $change): void
    {
        $handOver = new PublishBootHandOver($project, $change->id->value, $change->head->hash);
        $handedBack = $this->handOvers->standingFor($handOver);

        if ($handedBack instanceof HandedBackBoot && $this->published->arePublishedFor($project, $change->id->value) && !$this->isShown($change, $handOver, $handedBack)) {
            $this->commands->dispatch($handOver);
        }
    }

    // This hand-back's answer without the reason counts as well, because a reason the secret scan refuses is never shown and would be queued on every pass; an earlier hand-back's does not, because this one's reason may be fit to show.
    private function isShown(OpenChange $change, PublishBootHandOver $handOver, HandedBackBoot $handedBack): bool
    {
        return $this->shown->arePublished($change->id, $this->answer->of($handOver, $handedBack))
            || $this->shown->arePublished($change->id, $this->answer->withoutReason($handOver, $handedBack));
    }
}
