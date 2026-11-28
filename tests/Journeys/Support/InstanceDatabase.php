<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PDO;
use RuntimeException;

// Reads the instance's own SQLite file (the DATABASE_URL bin/instance gives the journey), so a journey sees the transport and the ledger as the consumer left them.
final readonly class InstanceDatabase
{
    private const string SCHEME = 'sqlite:///';
    private const string QUEUE = 'messenger_messages';
    private const string DEFAULT_QUEUE = 'default';

    public function __construct(private PDO $pdo)
    {
    }

    public static function ofTheInstance(): self
    {
        $url = getenv('DATABASE_URL');

        if (!is_string($url) || !str_starts_with($url, self::SCHEME)) {
            throw new RuntimeException('DATABASE_URL is not a sqlite:/// address: run the journeys with bin/check --journeys.');
        }

        return new self(new PDO('sqlite:'.substr($url, strlen(self::SCHEME)), null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]));
    }

    public function queued(string $messageClass): int
    {
        return $this->count('SELECT COUNT(*) FROM '.self::QUEUE.' WHERE queue_name = ? AND (body || headers) LIKE ?', [self::DEFAULT_QUEUE, '%'.str_replace('\\', '%', $messageClass).'%']);
    }

    // A message the transport took back for a retry carries Messenger's RedeliveryStamp, so a message of the class with it is one that waits for its next try.
    public function retried(string $messageClass): int
    {
        return $this->count('SELECT COUNT(*) FROM '.self::QUEUE.' WHERE queue_name = ? AND (body || headers) LIKE ? AND (body || headers) LIKE ?', [self::DEFAULT_QUEUE, '%'.str_replace('\\', '%', $messageClass).'%', '%RedeliveryStamp%']);
    }

    public function waiting(): int
    {
        return $this->count('SELECT COUNT(*) FROM '.self::QUEUE.' WHERE queue_name = ?', [self::DEFAULT_QUEUE]);
    }

    // Counted apart, because the Doctrine transport hands a delivered message out again only after redeliver_timeout. Of every class, because a fetch takes the oldest waiting messages, whichever class an earlier step left first in line.
    public function fetchedNotAcknowledged(): int
    {
        return $this->count('SELECT COUNT(*) FROM '.self::QUEUE.' WHERE queue_name = ? AND delivered_at IS NOT NULL', [self::DEFAULT_QUEUE]);
    }

    public function makeFetchedMessagesAvailable(): void
    {
        $this->pdo->exec('UPDATE '.self::QUEUE.' SET delivered_at = NULL WHERE queue_name = \''.self::DEFAULT_QUEUE.'\'');
    }

    public function ledgerRows(string $kind): int
    {
        return $this->count('SELECT COUNT(*) FROM ledger_event WHERE kind = ?', [$kind]);
    }

    /**
     * @return list<array<mixed>>
     */
    public function payloads(string $kind, int $limit): array
    {
        $statement = $this->pdo->prepare('SELECT payload FROM ledger_event WHERE kind = ? ORDER BY id DESC LIMIT '.$limit);
        $statement->execute([$kind]);

        return array_values(array_filter(array_map(static fn (mixed $payload): mixed => is_string($payload) ? json_decode($payload, true) : null, $statement->fetchAll(PDO::FETCH_COLUMN)), is_array(...)));
    }

    /**
     * @param list<string> $parameters
     */
    private function count(string $sql, array $parameters): int
    {
        $statement = $this->pdo->prepare($sql);
        $statement->execute($parameters);

        return (int) $statement->fetchColumn();
    }
}
