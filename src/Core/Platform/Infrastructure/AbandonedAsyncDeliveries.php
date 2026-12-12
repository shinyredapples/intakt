<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use Intakt\Core\Platform\Contract\PlatformServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as QueueConnection;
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
        $connection = $this->doctrine->getConnection((string) $configuration['connection']);
        assert($connection instanceof Connection);

        return new AsyncQueue($connection, (string) $configuration['table_name'], (string) $configuration['queue_name']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function deliveredRows(AsyncQueue $queue): array
    {
        return $queue->connection->createQueryBuilder()
            ->select('id', 'body', 'headers', 'delivered_at')
            ->from($queue->table)
            ->where('queue_name = :queue')
            ->andWhere('delivered_at IS NOT NULL')
            ->orderBy('id')
            ->setParameter('queue', $queue->name)
            ->executeQuery()
            ->fetchAllAssociative();
    }

    /**
     * @param array<string, mixed> $row
     */
    private function giveBackWhenAbandoned(AsyncQueue $queue, array $row): int
    {
        if (!$this->isRecovered($row)) {
            return 0;
        }

        $delivery = $this->locks->hold((string) $row['id']);

        if (!$delivery instanceof HeldDelivery) {
            return 0;
        }

        try {
            return $this->undeliver($queue, $row);
        } finally {
            $delivery->release();
        }
    }

    // A row this start cannot read is left for redeliver_timeout, because only its message tells whether it is one recovery may give back.
    /**
     * @param array<string, mixed> $row
     */
    private function isRecovered(array $row): bool
    {
        $headers = json_decode((string) $row['headers'], true);

        if (!is_array($headers)) {
            return false;
        }

        try {
            $message = $this->serializer->decode(['body' => (string) $row['body'], 'headers' => $headers])->getMessage();
        } catch (MessageDecodingFailedException) {
            return false;
        }

        return array_all($this->skipped, static fn (string $class): bool => !$message instanceof $class);
    }

    // Only while the row still holds the delivery recovery read, so one acknowledged or handed out again meanwhile stays as it is.
    /**
     * @param array<string, mixed> $row
     */
    private function undeliver(AsyncQueue $queue, array $row): int
    {
        return (int) $queue->connection->createQueryBuilder()
            ->update($queue->table)
            ->set('delivered_at', 'NULL')
            ->where('id = :id')
            ->andWhere('queue_name = :queue')
            ->andWhere('delivered_at = :delivered')
            ->setParameter('id', $row['id'])
            ->setParameter('queue', $queue->name)
            ->setParameter('delivered', $row['delivered_at'])
            ->executeStatement();
    }
}
