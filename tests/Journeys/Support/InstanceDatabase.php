<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use JsonException;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Stamp\MessageDecodingFailedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use Symfony\Component\Messenger\Stamp\StampInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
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
        return count(array_filter($this->queuedEnvelopes(), static fn (Envelope $envelope): bool => $envelope->getMessage()::class === $message));
    }

    /**
     * @param class-string $message
     */
    public function retried(string $message): int
    {
        return count(array_filter($this->queuedEnvelopes(), static fn (Envelope $envelope): bool => $envelope->getMessage()::class === $message && $envelope->last(RedeliveryStamp::class) instanceof StampInterface));
    }

    // Each row is decoded by the transport's own serializer, because PhpSerializer keeps the class and the stamps inside the body and writes no headers; the decoded envelope is never searched as text, so a message that only mentions a name counts as neither.
    /**
     * @return list<Envelope>
     */
    private function queuedEnvelopes(): array
    {
        $envelopes = [];

        foreach ($this->connection->fetchAllAssociative('SELECT body, headers FROM messenger_messages WHERE queue_name = ?', [self::QUEUE]) as $row) {
            $envelopes[] = $this->decoded($row['body'], $this->headers($row['headers']));
        }

        return $envelopes;
    }

    /**
     * @param array<mixed> $headers
     */
    private function decoded(mixed $body, array $headers): Envelope
    {
        try {
            $envelope = $this->serializer->decode(['body' => $body, 'headers' => $headers]);
        } catch (MessageDecodingFailedException $exception) {
            throw new UnexpectedValueException('A queued message cannot be decoded: '.$exception->getMessage(), 0, $exception);
        }

        $failure = $envelope->getMessage();

        if ($failure instanceof MessageDecodingFailedException) {
            throw new UnexpectedValueException('A queued message cannot be decoded: '.$failure->getMessage(), 0, $failure);
        }

        return $envelope->last(MessageDecodingFailedStamp::class) instanceof StampInterface ? throw new UnexpectedValueException('A queued message names a class that does not exist.') : $envelope;
    }

    // An empty JSON list passes because json_encode() writes an empty map as one, which is what the Doctrine transport stores for PhpSerializer.
    /**
     * @return array<mixed>
     */
    private function headers(mixed $json): array
    {
        try {
            $headers = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('A queued message has headers that are not JSON: '.$exception->getMessage(), 0, $exception);
        }

        return is_array($headers) && ([] === $headers || !array_is_list($headers)) ? $headers : throw new UnexpectedValueException('A queued message has headers that are not a JSON object.');
    }
}
