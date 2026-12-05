<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use JsonException;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;
use UnexpectedValueException;

// The instance's queue table as a journey reads it: which messages wait in it and which came back after a failed delivery.
final readonly class InstanceDatabase
{
    public function __construct(private Connection $connection)
    {
    }

    public static function at(string $sqlitePath): self
    {
        return new self(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'path' => $sqlitePath]));
    }

    /**
     * @param class-string $message
     */
    public function queued(string $message): int
    {
        return count(array_filter($this->headersOfAllMessages(), static fn (array $headers): bool => ($headers['type'] ?? null) === $message));
    }

    /**
     * @param class-string $message
     */
    public function retried(string $message): int
    {
        $stamp = 'X-Message-Stamp-'.RedeliveryStamp::class;

        return count(array_filter($this->headersOfAllMessages(), static fn (array $headers): bool => ($headers['type'] ?? null) === $message && array_key_exists($stamp, $headers)));
    }

    // Only the headers column is read, never the body or a header's value, because a message may mention another class's name in its text.
    /**
     * @return list<array<mixed>>
     */
    private function headersOfAllMessages(): array
    {
        $headers = [];

        foreach ($this->connection->fetchFirstColumn('SELECT headers FROM messenger_messages') as $json) {
            $headers[] = $this->decoded($json);
        }

        return $headers;
    }

    /**
     * @return array<mixed>
     */
    private function decoded(mixed $json): array
    {
        try {
            $headers = is_string($json) ? json_decode($json, true, 512, JSON_THROW_ON_ERROR) : null;
        } catch (JsonException $exception) {
            throw new UnexpectedValueException('A queued message has headers that are not JSON: '.$exception->getMessage(), 0, $exception);
        }

        return is_array($headers) ? $headers : throw new UnexpectedValueException('A queued message has headers that are not a JSON object.');
    }
}
