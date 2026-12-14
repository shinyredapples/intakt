<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// Gives back to the async queue every delivery whose consumer is gone, so a restart does not leave its messages waiting for the redeliver timeout; a delivery is given back only on proof, and doubt always waits for the timeout.
final readonly class AbandonedAsyncDeliveries
{
    /**
     * @param class-string $messageLeftToItsTimeout
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        #[Autowire(env: 'MESSENGER_TRANSPORT_DSN')]
        private string $dsn,
        #[Autowire(service: 'messenger.default_serializer')]
        private SerializerInterface $serializer,
        private AsyncDeliveryLocks $locks,
        // Wired in config/services.yaml, because the reviewer's hold must be ended with its delivery and Platform knows no Review class.
        private string $messageLeftToItsTimeout,
    ) {
    }

    public function giveBack(): int
    {
        $queue = $this->asyncQueue();
        $claim = $this->locks->claimForRecovery();

        try {
            $delivered = $this->deliveredRows($queue);
            $givenBack = 0;

            foreach ($this->locks->deliveryIdsWithLockFiles() as $deliveryId) {
                $givenBack += $this->judged($queue, $deliveryId, $delivered[$deliveryId] ?? null) ? 1 : 0;
            }

            return $givenBack;
        } finally {
            $claim->release();
        }
    }

    // The table and queue are read from the transport's own DSN, so the recovery never looks at another queue than the one its consumers take from.
    private function asyncQueue(): AsyncQueue
    {
        if (!str_starts_with($this->dsn, 'doctrine://')) {
            throw AsyncQueueNotRecoverable::notOnDoctrine();
        }

        // Checked here, because a renamed class would otherwise give back the deliveries it was meant to keep.
        if (!class_exists($this->messageLeftToItsTimeout)) {
            throw AsyncQueueNotRecoverable::unknownMessage($this->messageLeftToItsTimeout);
        }

        $configuration = DoctrineQueue::buildConfiguration($this->dsn);
        $connection = $this->doctrine->getConnection($configuration['connection']);

        return $connection instanceof Connection
            ? new AsyncQueue($connection, $configuration['table_name'], $configuration['queue_name'])
            : throw AsyncQueueNotRecoverable::notOnDoctrine();
    }

    /**
     * @return array<string, array{body: string, headers: string, delivered_at: string}>
     */
    private function deliveredRows(AsyncQueue $queue): array
    {
        $rows = $queue->connection->fetchAllAssociative(
            sprintf('SELECT id, body, headers, delivered_at FROM %s WHERE queue_name = ? AND delivered_at IS NOT NULL', $queue->connection->quoteSingleIdentifier($queue->table)),
            [$queue->name],
        );
        $delivered = [];

        foreach ($rows as $row) {
            $delivered[(string) $row['id']] = ['body' => (string) $row['body'], 'headers' => (string) $row['headers'], 'delivered_at' => (string) $row['delivered_at']];
        }

        return $delivered;
    }

    // Every free lock file is removed once judged, because it either proved its row abandoned or proves nothing any more; a reviewer's is kept with its row for the recovery that ends its hold.
    /**
     * @param ?array{body: string, headers: string, delivered_at: string} $row
     */
    private function judged(AsyncQueue $queue, string $deliveryId, ?array $row): bool
    {
        if (null !== $row && $this->leftToItsTimeout($row)) {
            return false;
        }

        $held = $this->locks->freeHold($deliveryId);

        if (!$held instanceof HeldDelivery) {
            return false;
        }

        try {
            return null !== $row && $this->abandoned($held, $row) && $this->givenBackToTheQueue($queue, $deliveryId, $row['delivered_at']);
        } finally {
            $held->release();
        }
    }

    // A body that cannot be decoded is left alone too, because it might be the very message that must wait.
    /**
     * @param array{body: string, headers: string, delivered_at: string} $row
     */
    private function leftToItsTimeout(array $row): bool
    {
        $headers = json_decode($row['headers'], true);

        if (!is_array($headers)) {
            return true;
        }

        try {
            $message = $this->serializer->decode(['body' => $row['body'], 'headers' => $headers])->getMessage();
        } catch (MessageDecodingFailedException) {
            return true;
        }

        return $message instanceof $this->messageLeftToItsTimeout;
    }

    /**
     * @param array{body: string, headers: string, delivered_at: string} $row
     */
    private function abandoned(HeldDelivery $held, array $row): bool
    {
        $deliveredAt = HeldDelivery::dateIn($row['delivered_at']);

        return $deliveredAt instanceof DateTimeImmutable && $this->locks->provesAbandoned($held, $deliveredAt);
    }

    // Only while the row still carries the delivered_at the proof was checked against, so a consumer that took it again in the meantime keeps it.
    private function givenBackToTheQueue(AsyncQueue $queue, string $deliveryId, string $deliveredAt): bool
    {
        return 1 === (int) $queue->connection->executeStatement(
            sprintf('UPDATE %s SET delivered_at = NULL WHERE id = ? AND queue_name = ? AND delivered_at = ?', $queue->connection->quoteSingleIdentifier($queue->table)),
            [$deliveryId, $queue->name, $deliveredAt],
        );
    }
}
