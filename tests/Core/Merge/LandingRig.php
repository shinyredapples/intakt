<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Merge;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Merge\Domain\ReadyHead;
use Intakt\Core\Merge\Infrastructure\LandingJobLocks;
use Intakt\Core\Merge\Infrastructure\LandingSlots;
use Intakt\Core\Merge\Infrastructure\LandingTurns;
use Intakt\Core\Merge\Infrastructure\StoredLandingBoards;
use Intakt\Core\Merge\UseCase\CheckLandingSlots\CheckLandingSlotsHandler;
use Intakt\Core\Merge\UseCase\HandReadyHead\HandReadyHead;
use Intakt\Core\Merge\UseCase\Land\Land;
use Intakt\Core\Merge\UseCase\Land\LandHandler;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Tests\Application\EmptyDatabase;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\Test\TestContainer;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The landing module on the test database with the mapped schema and the real ledger, a bus that keeps the landing jobs it is given, and an in-memory lock store a test can hold a project's lock in as another worker would.
final class LandingRig implements MessageBusInterface
{
    /** @var list<Land> */
    public array $queued = [];

    public readonly MockClock $clock;

    public readonly LockFactory $lockFactory;

    public readonly Ledger $ledger;

    private readonly Connection $connection;

    public function __construct(TestContainer $container)
    {
        EmptyDatabase::in($container);
        $manager = $container->get(EntityManagerInterface::class);
        new SchemaTool($manager)->createSchema($manager->getMetadataFactory()->getAllMetadata());
        $this->connection = $manager->getConnection();
        $this->ledger = $container->get(Ledger::class);
        $this->clock = new MockClock('2026-12-19 10:00:00', 'UTC');
        $this->lockFactory = new LockFactory(new InMemoryStore());
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($message instanceof Land) {
            $this->queued[] = $message;
        }

        return new Envelope($message);
    }

    public function slots(): LandingSlots
    {
        return new LandingSlots($this->connection);
    }

    public function turns(?Ledger $ledger = null): LandingTurns
    {
        return new LandingTurns($this->slots(), $ledger ?? $this->ledger, $this, $this->clock);
    }

    public function queue(): HandReadyHead
    {
        return new HandReadyHead($this->slots(), $this->turns(), $this->clock);
    }

    public function land(): LandHandler
    {
        return new LandHandler($this->slots(), $this->turns(), new LandingJobLocks($this->lockFactory), $this->clock);
    }

    public function check(?Ledger $ledger = null, LoggerInterface $logger = new NullLogger(), ?LockFactory $locks = null): CheckLandingSlotsHandler
    {
        return new CheckLandingSlotsHandler($this->slots(), $this->turns($ledger), new LandingJobLocks($locks ?? $this->lockFactory), $this->clock, $logger);
    }

    public function boards(): StoredLandingBoards
    {
        return new StoredLandingBoards($this->slots());
    }

    public function hand(string $project, string $change, string $head): void
    {
        $this->queue()->handReadyHead($project, new ChangeId($change), new CommitId($head));
    }

    // Also consumes the jobs dispatched during a hand-off, because a landing queues the next holder's job, and a test that ran only the first job would never see the slot pass on.
    public function runQueuedJobs(): void
    {
        while ([] !== $this->queued) {
            $job = array_shift($this->queued);
            $this->land()($job);
        }
    }

    public function holderOf(string $project): ?string
    {
        return $this->slots()->holderOf($project)?->change;
    }

    /**
     * @return list<string>
     */
    public function waitingIn(string $project): array
    {
        return array_map(static fn (ReadyHead $ready): string => $ready->change, $this->slots()->waiting($project));
    }

    // Each landing line as its kind and payload fields, in append order, so a test reads the whole history of the slot at once.
    /**
     * @return list<string>
     */
    public function lines(): array
    {
        $lines = [];
        foreach ($this->ledger->readOfKinds(LedgerEventKind::LandingSlotTaken, LedgerEventKind::LandingHandedOff, LedgerEventKind::LandingSlotReleased) as $recorded) {
            $lines[] = $this->lineOf($recorded);
        }

        return $lines;
    }

    private function lineOf(RecordedEvent $recorded): string
    {
        $fields = json_decode($recorded->event->payload, true, flags: JSON_THROW_ON_ERROR);
        assert(is_array($fields));

        return $recorded->event->kind->value.' '.implode(' ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', array_diff_key($fields, ['head' => true])));
    }
}
