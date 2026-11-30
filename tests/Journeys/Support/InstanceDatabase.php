<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PDO;
use RuntimeException;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\PhpSerializer;

// Reads the instance's own SQLite file (the DATABASE_URL bin/instance gives the journey), so a journey sees the transport and the ledger as the consumer left them.
final readonly class InstanceDatabase
{
    private const string SCHEME = 'sqlite:///';
    private const string QUEUE = 'messenger_messages';
    private const string DEFAULT_QUEUE = 'default';

    private const string REDELIVERY_HEADER = 'X-Message-Stamp-'.RedeliveryStamp::class;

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
        return count($this->redeliveriesOf($messageClass));
    }

    // Redelivered after a failure, told by the RedeliveryStamp among the header keys or on the envelope, so a message that only names the stamp in its content is not counted.
    public function retried(string $messageClass): int
    {
        return count(array_filter($this->redeliveriesOf($messageClass)));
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
        $statement = $this->pdo->prepare('SELECT payload FROM ledger_event WHERE kind = ? ORDER BY position DESC LIMIT '.$limit);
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

    // Whether each queued message of the class was redelivered. Exactly the class, because a subclass or a message that names the class in its content is another message.
    /**
     * @return list<bool>
     */
    private function redeliveriesOf(string $messageClass): array
    {
        $statement = $this->pdo->prepare('SELECT body, headers FROM '.self::QUEUE.' WHERE queue_name = ?');
        $statement->execute([self::DEFAULT_QUEUE]);
        $redeliveries = [];

        while (is_array($row = $statement->fetch(PDO::FETCH_NUM))) {
            [$class, $redelivered] = $this->classAndRedelivery($row[0] ?? null, $row[1] ?? null);

            if ($class === $messageClass) {
                $redeliveries[] = $redelivered;
            }
        }

        return $redeliveries;
    }

    // A failure, not a skip, when a row cannot be read, because it could be the message the journey counts. Its text never quotes the row, because that is message content.
    /**
     * @return array{string, bool}
     */
    private function classAndRedelivery(mixed $body, mixed $headers): array
    {
        $headers = is_string($headers) ? json_decode($headers, true) : null;

        if (!is_array($headers)) {
            throw new RuntimeException('The headers of a queued message are not JSON.');
        }

        // Read from the headers when they name the class, because a serializer that writes headers puts the class in type and each stamp under a header key of its own.
        if (is_string($headers['type'] ?? null)) {
            return [$headers['type'], array_key_exists(self::REDELIVERY_HEADER, $headers)];
        }

        // PhpSerializer otherwise, because messenger.yaml names no serializer, so the instance's transport writes no headers and the whole envelope in body.
        $envelope = new PhpSerializer()->decode(['body' => is_string($body) ? $body : '']);

        if ($envelope->getMessage() instanceof MessageDecodingFailedException || $envelope->last(MessageDecodingFailedStamp::class) instanceof StampInterface) {
            throw new RuntimeException('The body of a queued message could not be decoded.');
        }

        return [$envelope->getMessage()::class, $envelope->last(RedeliveryStamp::class) instanceof StampInterface];
    }
}
