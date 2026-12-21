<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Connection;
use Doctrine\Persistence\ManagerRegistry;
use ReflectionProperty;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\Connection as DoctrineQueue;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Receiver\ListableReceiverInterface;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;

// Tells a reviewer whose message still waits in the async queue from one whose message is gone, so a recovery asks again only the second: a copy beside a waiting message would cycle through a closed start gate and pile up.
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
        if (!str_starts_with($this->dsn, 'doctrine://')) {
            return array_any([...$this->queue->all()], static fn (Envelope $envelope): bool => self::names($envelope->getMessage(), $reviewerId));
        }

        return array_any($this->rowsMentioning($reviewerId), fn (array $row): bool => $this->rowNames($row, $reviewerId));
    }

    private static function names(object $message, string $reviewerId): bool
    {
        return $message instanceof ReviewWithReviewer && new ReflectionProperty($message, 'reviewerId')->isInitialized($message) && $reviewerId === $message->reviewerId;
    }

    // Only the rows whose body holds the reviewer's id, so a pass decodes no unrelated message; the id is a UUID, which holds no LIKE wildcard.
    /**
     * @return list<array<string, mixed>>
     */
    private function rowsMentioning(string $reviewerId): array
    {
        ['connection' => $name, 'table_name' => $table, 'queue_name' => $queueName] = DoctrineQueue::buildConfiguration($this->dsn);
        $connection = $this->doctrine->getConnection(is_string($name) ? $name : null);
        assert($connection instanceof Connection && is_string($table) && is_string($queueName));

        return $connection->fetchAllAssociative(
            sprintf('SELECT body, headers FROM %s WHERE queue_name = ? AND body LIKE ?', $connection->quoteSingleIdentifier($table)),
            [$queueName, '%'.$reviewerId.'%'],
        );
    }

    // A row that mentions the reviewer but does not decode counts as its message, because a doubt must wait rather than queue a second copy; the worker parks such a row, and then it is gone.
    /**
     * @param array<string, mixed> $row
     */
    private function rowNames(array $row, string $reviewerId): bool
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

        return $message instanceof MessageDecodingFailedException || self::names($message, $reviewerId);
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
