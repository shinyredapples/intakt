<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\BootHandOvers;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishBootHandOverHandler;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedBackBoots;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Hands a queued failed-boot hand-over to its handler as a worker does, so the tests that publish one share a single wiring of it.
final readonly class BootHandOverDelivery
{
    public function __construct(
        private ScriptedGitHub $github,
        private Ledger $ledger,
        private ReviewRounds $rounds,
        private LockFactory $locks = new LockFactory(new InMemoryStore()),
        private LoggerInterface $log = new NullLogger(),
    ) {
    }

    public function deliver(PublishBootHandOver $handOver, string $mode = 'reviewer-for-loop'): void
    {
        $published = new PublishedReviews(new ConfiguredProjectModes(['alpha' => $mode]), new HandedOverChanges($this->ledger));
        $handOvers = new BootHandOvers(new HandedBackBoots($this->ledger), $this->rounds);

        new PublishBootHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), $handOvers, new BootHandOverAnswer(), $this->log)($handOver);
    }
}
