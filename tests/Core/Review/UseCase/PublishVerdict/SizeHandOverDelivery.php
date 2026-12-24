<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Review\Contract\PublishSizeHandOver;
use Intakt\Core\Review\UseCase\PublishVerdict\ChangePublications;
use Intakt\Core\Review\UseCase\PublishVerdict\PublishSizeHandOverHandler;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOverAnswer;
use Intakt\Core\Review\UseCase\PublishVerdict\SizeHandOvers;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewRounds;
use Intakt\Core\ReviewerForLoop\Infrastructure\ConfiguredProjectModes;
use Intakt\Core\Watcher\Contract\HandedOverChanges;
use Intakt\Core\Watcher\Contract\PublishedReviews;
use Intakt\Tests\Plugin\GitHubForge\ScriptedGitHub;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Hands a queued size hand-over to its handler as a worker does, so the tests that publish one share a single wiring of it.
final readonly class SizeHandOverDelivery
{
    public function __construct(
        private ScriptedGitHub $github,
        private Ledger $ledger,
        private ReviewRounds $rounds,
        private LockFactory $locks = new LockFactory(new InMemoryStore()),
        private LoggerInterface $log = new NullLogger(),
    ) {
    }

    /**
     * @param array<string, string> $modes
     */
    public function deliver(PublishSizeHandOver $handOver, array $modes = ['alpha' => 'reviewer-for-loop']): void
    {
        $published = new PublishedReviews(new ConfiguredProjectModes($modes), new HandedOverChanges($this->ledger));
        $handOvers = new SizeHandOvers($this->ledger, $this->rounds, $this->log);

        new PublishSizeHandOverHandler($published, $this->github->forge(), new ChangePublications($this->locks), $handOvers, new SizeHandOverAnswer(), $this->log)($handOver);
    }
}
