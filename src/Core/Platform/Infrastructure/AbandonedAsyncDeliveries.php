<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
use Symfony\Component\Messenger\Exception\InvalidArgumentException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// Gives back to the async queue what a consumer of an earlier start left delivered, so its message runs again at once instead of after redeliver_timeout. The DSN, options and serializer are the async transport's own, handed over by TrackAsyncReceiverPass.
final readonly class AbandonedAsyncDeliveries
{
    private const string DOCTRINE = 'doctrine://';

    /**
     * @param array<string, mixed> $options
     * @param list<class-string>   $skipped
     */
    public function __construct(
        private ManagerRegistry $doctrine,
        private AsyncDeliveryLocks $locks,
        private SerializerInterface $serializer,
        private string $dsn,
        private array $options,
        #[Autowire(param: PlatformServices::ASYNC_RECOVERY_SKIPS)]
        private array $skipped,
    ) {
    }

    public function giveBack(): int
    {
        if (!str_starts_with($this->dsn, self::DOCTRINE)) {
            return 0;
        }

        $queue = $this->queue();
        $claim = $this->locks->claim();

        try {
            $given = 0;

            foreach ($this->deliveredRows($queue) as $row) {
                $given += $this->giveBackWhenAbandoned($queue, $row);
            }

            $this->locks->removeIdle();

            return $given;
        } finally {
            $claim->release();
        }
    }

    // Built as Symfony's Doctrine transport builds it, so the table and queue name are the ones its consumers read.
    private function queue(): AsyncQueue
    {
        $configuration = QueueConnection::buildConfiguration($this->dsn, array_diff_key($this->options, ['transport_name' => true]));
        $connection = $this->doctrine->getConnection($this->setting($configuration, 'connection'));
        assert($connection instanceof Connection);

        return new AsyncQueue($connection, $this->setting($configuration, 'table_name'), $this->setting($configuration, 'queue_name'));
    }

    /**
     * @param array<array-key, mixed> $configuration
     */
    private function setting(array $configuration, string $name): string
    {
        $value = $configuration[$name] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new InvalidArgumentException(sprintf('The async transport names no %s, so its deliveries cannot be recovered.', $name));
    }

    /**
     * @return list<DeliveredRow>
     */
    private function deliveredRows(AsyncQueue $queue): array
    {
        $rows = $queue->connection->createQueryBuilder()
            ->select('id', 'body', 'headers', 'delivered_at')
            ->from($queue->table)
            ->where('queue_name = :queue')
            ->andWhere('delivered_at IS NOT NULL')
            ->orderBy('id')
            ->setParameter('queue', $queue->name)
            ->executeQuery()
            ->fetchAllAssociative();

        return array_values(array_filter(array_map(DeliveredRow::from(...), $rows)));
    }

    private function giveBackWhenAbandoned(AsyncQueue $queue, DeliveredRow $row): int
    {
        if (!$this->isRecovered($row)) {
            return 0;
        }

        $consumers = $this->locks->holdWhenNoConsumerIsAlive($row->id, $row->deliveredAt);

        // A row without a lock file written since its delivered_at is left for redeliver_timeout, because a consumer of a release without delivery locks may still work on it in an outgoing container on the same volume, and a consumer that holds the claim makes the file before recovery can read the row.
        if (null === $consumers || [] === $consumers) {
            return 0;
        }

        try {
            return $this->undeliver($queue, $row);
        } finally {
            array_map(static fn (HeldDelivery $consumer) => $consumer->release(), $consumers);
        }
    }

    // A row this start cannot read is left for redeliver_timeout, because only its message tells whether it is one recovery may give back.
    private function isRecovered(DeliveredRow $row): bool
    {
        $headers = $this->headersOf($row);

        if (null === $headers) {
            return false;
        }

        try {
            $envelope = $this->serializer->decode(['body' => $row->body, 'headers' => $headers]);
        } catch (MessageDecodingFailedException) {
            return false;
        }

        $message = $envelope->getMessage();

        // Left alone because Symfony's serializers return an undecodable row as an envelope whose message is the failure, so only its own message could tell whether recovery may give it back.
        if ($message instanceof MessageDecodingFailedException) {
            return false;
        }

        return array_all($this->skipped, static fn (string $class): bool => !$message instanceof $class);
    }

    // A JSON object of string values, as Symfony's Doctrine connection stores them, so a row reads here as it reads for its consumer.
    /**
     * @return ?array<string, string>
     */
    private function headersOf(DeliveredRow $row): ?array
    {
        $decoded = json_decode($row->headers, true);

        if (!is_array($decoded)) {
            return null;
        }

        $headers = [];

        foreach ($decoded as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }

            $headers[$name] = $value;
        }

        return $headers;
    }

    // Only while the row still holds the delivery recovery read, so one acknowledged or handed out again meanwhile stays as it is.
    private function undeliver(AsyncQueue $queue, DeliveredRow $row): int
    {
        return (int) $queue->connection->createQueryBuilder()
            ->update($queue->table)
            ->set('delivered_at', 'NULL')
            ->where('id = :id')
            ->andWhere('queue_name = :queue')
            ->andWhere('delivered_at = :delivered')
            ->setParameter('id', $row->id)
            ->setParameter('queue', $queue->name)
            ->setParameter('delivered', $row->deliveredAt)
            ->executeStatement();
    }
}
