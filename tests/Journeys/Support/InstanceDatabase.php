<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewWithReviewer;
use JsonException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\ErrorDetailsStamp;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use Throwable;
use UnexpectedValueException;

final readonly class InstanceDatabase
{
    private const string QUEUE = 'default';

    public function __construct(private Connection $connection, private SerializerInterface $serializer)
    {
    }

    public static function at(string $sqlitePath, SerializerInterface $serializer): self
    {
        return new self(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $sqlitePath]), $serializer);
    }

    /**
     * @param class-string $message
     */
    public function queued(string $message): int
    {
        return count(array_filter($this->queuedRows(), static fn (array $row): bool => $row['type'] === $message));
    }

    /**
     * @param class-string $message
     */
    public function retried(string $message): int
    {
        return count(array_filter($this->queuedRows(), static fn (array $row): bool => $row['type'] === $message && $row['redelivered']));
    }

    // Matched by the reviewer's id, not only by the class, so a retry of another reviewer's message never counts for this one; the failure is the one Messenger recorded on the retry, so a retry for another reason does not count either.
    /**
     * @param class-string<Throwable> $failure
     */
    public function reviewerRetriedAfter(string $reviewerId, string $failure): bool
    {
        return array_any($this->messagesOf($reviewerId), static fn (Envelope $envelope): bool => $envelope->last(RedeliveryStamp::class) instanceof StampInterface && $envelope->last(ErrorDetailsStamp::class)?->getExceptionClass() === $failure);
    }

    // Any row of the reviewer's message on the queue, also one a consumer already took (a delivery time set), because a consumer killed before it settled the message leaves the row there until it is handed out again.
    public function holdsReviewer(string $reviewerId): bool
    {
        return [] !== $this->messagesOf($reviewerId);
    }

    // Delivered rows count too, because a worker deletes the message it runs only after its handler's transaction has committed, and sends a retry before it deletes the failed one; so an empty queue means no worker still writes for a message.
    public function holdsNoMessage(): bool
    {
        return false === $this->connection->fetchOne(QueueReadHook::PRESENCE_QUERY, [self::QUEUE]);
    }

    // Compared as the table's own text, in UTC at whole seconds, because that is how the transport writes available_at and compares it when it fetches.
    public function rowsAt(DateTimeImmutable $now): QueueRows
    {
        $moment = $now->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $rows = $this->connection->fetchAllAssociative('SELECT available_at, delivered_at FROM messenger_messages WHERE queue_name = ?', [self::QUEUE]);
        $waiting = array_filter($rows, static fn (array $row): bool => null === $row['delivered_at']);
        $future = array_filter($waiting, static fn (array $row): bool => $row['available_at'] > $moment);

        return new QueueRows(count($rows) - count($waiting), count($waiting) - count($future), count($future));
    }

    /**
     * @return list<Envelope>
     */
    private function messagesOf(string $reviewerId): array
    {
        $messages = [];

        foreach ($this->connection->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE]) as $row) {
            $envelope = $this->decoded(is_string($row['body']) ? $row['body'] : throw new UnexpectedValueException('A queued message has a body that is not text.'), $this->headers($row['headers']));
            $message = $envelope->getMessage();

            if ($message instanceof ReviewWithReviewer && $message->reviewerId === $reviewerId) {
                $messages[] = $envelope;
            }
        }

        return $messages;
    }

    // A serializer that writes a `type` header (Messenger's Serializer) is read from its header keys alone, so a redelivery stamp counts by its key whatever its value; PhpSerializer writes no headers and keeps the class and the stamps in the body, so its rows are decoded by the transport's own serializer. Neither path searches text, so a message that only mentions a name counts as neither.
    /**
     * @return list<array{type: string, redelivered: bool}>
     */
    private function queuedRows(): array
    {
        $rows = [];

        foreach ($this->connection->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE]) as $row) {
            $headers = $this->headers($row['headers']);

            if (array_key_exists('type', $headers)) {
                $rows[] = ['type' => $headers['type'], 'redelivered' => array_key_exists('X-Message-Stamp-'.RedeliveryStamp::class, $headers)];

                continue;
            }

            $envelope = $this->decoded(is_string($row['body']) ? $row['body'] : throw new UnexpectedValueException('A queued message has a body that is not text.'), $headers);
            $rows[] = ['type' => $envelope->getMessage()::class, 'redelivered' => $envelope->last(RedeliveryStamp::class) instanceof StampInterface];
        }

        return $rows;
    }

    // An empty JSON list passes because json_encode() writes an empty map as one, which is what the Doctrine transport stores for PhpSerializer.
    /**
     * @return array<string, string>
     */
    private function headers(mixed $json): array
    {
        try {
            $headers = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('A queued message has headers that are not JSON: '.$exception->getMessage(), 0, $exception);
        }

        $strings = [];

        foreach (is_array($headers) ? $headers : throw new UnexpectedValueException('A queued message has headers that are not a JSON object.') as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                throw new UnexpectedValueException('A queued message has headers that are not a JSON object of strings.');
            }

            $strings[$name] = $value;
        }

        return $strings;
    }

    /**
     * @param array<string, string> $headers
     */
    private function decoded(string $body, array $headers): Envelope
    {
        try {
            $envelope = $this->serializer->decode(['body' => $body, 'headers' => $headers]);
        } catch (MessageDecodingFailedException $exception) {
            throw new UnexpectedValueException('A queued message cannot be decoded: '.$exception->getMessage(), 0, $exception);
        }

        $failure = $envelope->getMessage();

        // PhpSerializer reports a body it cannot decode through MessageDecodingFailedException::wrap(): an envelope whose message is the exception, not a throw.
        if ($failure instanceof MessageDecodingFailedException) {
            throw new UnexpectedValueException('A queued message cannot be decoded: '.$failure->getMessage(), 0, $failure);
        }

        return $envelope->last(MessageDecodingFailedStamp::class) instanceof StampInterface ? throw new UnexpectedValueException('A queued message names a class that does not exist.') : $envelope;
    }
}
