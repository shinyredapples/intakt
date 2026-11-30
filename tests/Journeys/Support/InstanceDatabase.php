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
    private const string STAMP_PREFIX = 'X-Message-Stamp-';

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
        return count($this->headersOf($messageClass));
    }

    // Redelivered after a failure, told by the stamp's header key, so a message that only names the stamp in its body is not counted.
    public function retried(string $messageClass): int
    {
        return count(array_filter($this->headersOf($messageClass), static function (array $headers): bool {
            foreach (array_keys($headers) as $name) {
                if (str_starts_with((string) $name, self::STAMP_PREFIX) && str_ends_with((string) $name, 'RedeliveryStamp')) {
                    return true;
                }
            }

            return false;
        }));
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

    /**
     * @return list<array<mixed>>
     */
    private function headersOf(string $messageClass): array
    {
        $statement = $this->pdo->prepare('SELECT headers FROM '.self::QUEUE.' WHERE queue_name = ?');
        $statement->execute([self::DEFAULT_QUEUE]);
        $matching = [];

        foreach ($statement->fetchAll(PDO::FETCH_COLUMN) as $json) {
            $headers = is_string($json) ? json_decode($json, true) : null;

            // Exactly the class: a type that only starts with it, or a body that names it, is another message.
            if (is_array($headers) && ($headers['type'] ?? null) === $messageClass) {
                $matching[] = $headers;
            }
        }

        return $matching;
    }
}
