<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\UseCase\RecoverAsyncDeliveries;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use Intakt\Core\Platform\Infrastructure\AsyncDeliveryLocks;
use Intakt\Core\Platform\Infrastructure\HeldDelivery;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;

// Gives back to the async queue every delivery whose consumer is gone, so a restart does not leave its messages waiting for the redeliver timeout; a delivery is given back only on proof, and doubt always waits for the timeout.
final readonly class AbandonedAsyncDeliveries
{
    public function __construct(
        private ManagerRegistry $doctrine,
        #[Autowire(env: 'MESSENGER_TRANSPORT_DSN')]
        private string $dsn,
        #[Autowire(service: 'messenger.default_serializer')]
        private SerializerInterface $serializer,
        private AsyncDeliveryLocks $locks,
        private AbandonedDeliveryHolds $holds,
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
                $givenBack += $this->judged($queue, $deliveryId, $delivered) ? 1 : 0;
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

        ['connection' => $name, 'table_name' => $table, 'queue_name' => $queueName] = DoctrineQueue::buildConfiguration($this->dsn);
        $connection = is_string($name) ? $this->doctrine->getConnection($name) : null;

        return $connection instanceof Connection && is_string($table) && is_string($queueName)
            ? new AsyncQueue($connection, $table, $queueName)
            : throw AsyncQueueNotRecoverable::notOnDoctrine();
    }

    // A row whose columns do not read as the transport writes them is kept as null, so it is left alone with its files instead of passing for a row that is gone.
    /**
     * @return array<string, ?array{body: string, headers: array<string, string>, delivered_at: string}>
     */
    private function deliveredRows(AsyncQueue $queue): array
    {
        $rows = $queue->connection->fetchAllAssociative(
            sprintf('SELECT id, body, headers, delivered_at FROM %s WHERE queue_name = ? AND delivered_at IS NOT NULL', $queue->connection->quoteSingleIdentifier($queue->table)),
            [$queue->name],
        );
        $delivered = [];

        foreach ($rows as $row) {
            if (is_int($row['id']) || is_string($row['id'])) {
                $delivered[(string) $row['id']] = $this->readable($row);
            }
        }

        return $delivered;
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return ?array{body: string, headers: array<string, string>, delivered_at: string}
     */
    private function readable(array $row): ?array
    {
        $headers = is_string($row['headers']) ? json_decode($row['headers'], true) : null;

        if (!is_string($row['body']) || !is_string($row['delivered_at']) || !is_array($headers)) {
            return null;
        }

        $named = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }

            $named[$name] = $value;
        }

        return ['body' => $row['body'], 'headers' => $named, 'delivered_at' => $row['delivered_at']];
    }

    // Every free lock file is removed once judged, because it either proved its row abandoned or proves nothing any more.
    /**
     * @param array<string, ?array{body: string, headers: array<string, string>, delivered_at: string}> $delivered
     */
    private function judged(AsyncQueue $queue, string $deliveryId, array $delivered): bool
    {
        $row = $delivered[$deliveryId] ?? null;
        $message = null === $row ? null : $this->decoded($row);

        // A row that does not read or decode is left alone with its files, because the holds its message may carry cannot be ended without it.
        if (array_key_exists($deliveryId, $delivered) && null === $message) {
            return false;
        }

        $held = $this->locks->freeHold($deliveryId);

        if (!$held instanceof HeldDelivery) {
            return false;
        }

        try {
            if (null === $message) {
                $held->release();

                return false;
            }

            // Read again under the free lock, because a consumer that kept the row alive and died after the first read has moved delivered_at, and only the current value matches its marker.
            $deliveredAt = $this->currentDeliveredAt($queue, $deliveryId);
            // In one transaction, so a delivery is never given back with its hold left standing, nor a hold ended for a delivery kept.
            $givenBack = null !== $deliveredAt && $this->abandoned($held, $deliveredAt) && $queue->connection->transactional(
                fn (): bool => $this->givenBackToTheQueue($queue, $deliveryId, $deliveredAt) && $this->holdsEnded($queue, $deliveryId, $message),
            );
            // Boundary: a failed read or update keeps the files, because a transient database failure must not destroy the proof the next run needs.
        } catch (Throwable $failure) {
            $held->leaveFiles();

            throw $failure;
        }

        $held->release();

        return $givenBack;
    }

    /**
     * @param array{body: string, headers: array<string, string>, delivered_at: string} $row
     */
    private function decoded(array $row): ?object
    {
        try {
            $message = $this->serializer->decode(['body' => $row['body'], 'headers' => $row['headers']])->getMessage();
        } catch (MessageDecodingFailedException) {
            return null;
        }

        // Messenger's serializers wrap a body they cannot decode instead of throwing, so the worker can park it; that wrapper names no message whose hold could be ended.
        return $message instanceof MessageDecodingFailedException ? null : $message;
    }

    private function currentDeliveredAt(AsyncQueue $queue, string $deliveryId): ?string
    {
        $value = $queue->connection->fetchOne(
            sprintf('SELECT delivered_at FROM %s WHERE id = ? AND queue_name = ?', $queue->connection->quoteSingleIdentifier($queue->table)),
            [$deliveryId, $queue->name],
        );

        return is_string($value) ? $value : null;
    }

    private function abandoned(HeldDelivery $held, string $deliveredAtColumn): bool
    {
        $deliveredAt = HeldDelivery::dateIn($deliveredAtColumn);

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

    // On the queue's connection, inside the reset's transaction, so a hook that throws rolls the reset back with it.
    private function holdsEnded(AsyncQueue $queue, string $deliveryId, object $message): true
    {
        $this->holds->endHoldsOf($message, $deliveryId, $queue->connection);

        return true;
    }
}
