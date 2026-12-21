<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Connection;
use Intakt\Core\Review\UseCase\DecideRound\DecideRound;
use Doctrine\Persistence\ManagerRegistry;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// Tells a reviewer or a round's judging whose message still waits in the async queue from one whose message is gone, so a recovery queues again only the second: a reviewer's copy beside a waiting message would cycle through a closed start gate and pile up, and a judging's copy would call the judge model twice.
final readonly class ReviewerMessagesInQueue
{
    public function __construct(
        private ManagerRegistry $doctrine,
        #[Autowire(env: 'MESSENGER_TRANSPORT_DSN')]
        private string $dsn,
        #[Autowire(service: 'messenger.default_serializer')]
        private SerializerInterface $serializer,
        #[Autowire(service: 'messenger.transport.async')]
        private ListableReceiverInterface $queue,
    ) {
    }

    // On the Doctrine queue every row is read, delayed or handed to a worker too, because the transport lists only the rows a worker could take now, and a reviewer the start gate sent back waits in a delayed one.
    public function holdsOneFor(string $reviewerId): bool
    {
        return $this->holdsOneMatching($reviewerId, static fn (object $message): bool => $message instanceof ReviewWithReviewer && new ReflectionProperty($message, 'reviewerId')->isInitialized($message) && $reviewerId === $message->reviewerId);
    }

    // The round's judging, read the same way, because a judging still waiting, delayed by a retry or taken by a worker has no lease, and a copy beside it would call the judge model again.
    public function holdsJudgingOf(string $roundId): bool
    {
        return $this->holdsOneMatching($roundId, static fn (object $message): bool => $message instanceof DecideRound && new ReflectionProperty($message, 'roundId')->isInitialized($message) && $roundId === $message->roundId);
    }

    /**
     * @param Closure(object): bool $names
     */
    private function holdsOneMatching(string $id, Closure $names): bool
    {
        if (!str_starts_with($this->dsn, 'doctrine://')) {
            return array_any([...$this->queue->all()], static fn (Envelope $envelope): bool => $names($envelope->getMessage()));
        }

        return array_any($this->rowsMentioning($id), fn (array $row): bool => $this->rowNames($row, $names));
    }

    // Only the rows whose body holds the id, so a pass decodes no unrelated message; the id is a UUID, which holds no LIKE wildcard.
    /**
     * @return list<array<string, mixed>>
     */
    private function rowsMentioning(string $id): array
    {
        ['connection' => $name, 'table_name' => $table, 'queue_name' => $queueName] = DoctrineQueue::buildConfiguration($this->dsn);
        $connection = $this->doctrine->getConnection(is_string($name) ? $name : null);
        assert($connection instanceof Connection && is_string($table) && is_string($queueName));

        return $connection->fetchAllAssociative(
            sprintf('SELECT body, headers FROM %s WHERE queue_name = ? AND body LIKE ?', $connection->quoteSingleIdentifier($table)),
            [$queueName, '%'.$id.'%'],
        );
    }

    // A row that mentions the id but does not decode counts as its message, because a doubt must wait rather than queue a second copy; the worker parks such a row, and then it is gone.
    /**
     * @param array<string, mixed>   $row
     * @param Closure(object): bool $names
     */
    private function rowNames(array $row, Closure $names): bool
    {
        $body = $row['body'] ?? null;
        $headers = self::namedHeaders($row['headers'] ?? null);

        if (!is_string($body) || null === $headers) {
            return true;
        }

        try {
            $message = $this->serializer->decode(['body' => $body, 'headers' => $headers])->getMessage();
        } catch (MessageDecodingFailedException) {
            return true;
        }

        return $message instanceof MessageDecodingFailedException || $names($message);
    }

    /**
     * @return ?array<string, string>
     */
    private static function namedHeaders(mixed $column): ?array
    {
        $headers = is_string($column) ? json_decode($column, true) : null;

        if (!is_array($headers)) {
            return null;
        }

        $named = [];

        foreach ($headers as $name => $value) {
            if (!is_string($name) || !is_string($value)) {
                return null;
            }

            $named[$name] = $value;
        }

        return $named;
    }
}
