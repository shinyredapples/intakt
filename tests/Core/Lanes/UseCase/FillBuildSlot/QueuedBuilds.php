<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\UseCase\FillBuildSlot;

use Doctrine\DBAL\Connection;
use Intakt\Core\Build\Contract\BuildClaimedTask;
use Intakt\Core\Lanes\UseCase\FillBuildSlot\FillBuildSlot;
use Intakt\Core\Lanes\UseCase\ReleaseBuildSlot\ReleaseBuildSlot;
use Override;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;

// Keeps the builds a fill queues and whether a transaction was open when each was sent, so a test sees them without a worker building anything. A test can make the next sends of a build fail, and sees the releases a failed send queues and the fills a release queues.
final class QueuedBuilds implements MessageBusInterface
{
    /** @var list<BuildClaimedTask> */
    public array $messages = [];

    /** @var list<bool> */
    public array $sentInATransaction = [];

    /** @var list<FillBuildSlot|ReleaseBuildSlot> */
    public array $releases = [];

    public int $failingSends = 0;

    public function __construct(
        private readonly Connection $connection,
    ) {
    }

    // Without the claim time, because it is the clock's reading, which only the build's own tests and one fill test compare.
    /**
     * @return list<array{string, int, int, ?string}>
     */
    public function claims(): array
    {
        return array_map(static fn (BuildClaimedTask $build): array => [$build->project, $build->issue, $build->slot, $build->pullRequestBranch], $this->messages);
    }

    #[Override]
    public function dispatch(object $message, array $stamps = []): Envelope
    {
        if ($message instanceof ReleaseBuildSlot || $message instanceof FillBuildSlot) {
            $this->releases[] = $message;

            return new Envelope($message);
        }

        assert($message instanceof BuildClaimedTask);

        if (0 < $this->failingSends) {
            --$this->failingSends;

            throw new TransportException('The transport refused the send.');
        }

        $this->messages[] = $message;
        $this->sentInATransaction[] = $this->connection->isTransactionActive();

        return new Envelope($message);
    }
}
