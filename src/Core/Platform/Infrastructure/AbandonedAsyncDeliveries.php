<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Infrastructure;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use JsonException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Exception\MessageDecodingFailedException;
use Symfony\Component\Messenger\Transport\Serialization\SerializerInterface;
use ValueError;

// Gives back the async queue rows whose consumers are gone, so a restart does not leave their messages waiting for redeliver_timeout. A row is given back only on proof: no lock file of the row is held and one was written at or after its delivered_at.
final readonly class AbandonedAsyncDeliveries
{
    // Messenger's defaults, which the async transport in config/packages/messenger.yaml keeps; the failed transport shares the table under its own queue name.
    private const string TABLE = 'messenger_messages';
    private const string QUEUE = 'default';

    /**
     * @param list<class-string> $excluded
     */
    public function __construct(
        #[Autowire(service: 'doctrine.dbal.default_connection')]
        private Connection $connection,
        #[Autowire(service: 'messenger.default_serializer')]
        private SerializerInterface $serializer,
        private AsyncDeliveryLocks $locks,
        private array $excluded,
    ) {
    }

    // Under the exclusive claim, so no fetch is between Doctrine marking a row delivered and the receiver locking it.
    public function giveBack(): int
    {
        $claim = $this->locks->claimForRecovery();

        try {
            return array_sum(array_map($this->giveBackIfAbandoned(...), $this->locks->deliveriesWithLockFiles()));
        } finally {
            $claim->release();
        }
    }

    private function giveBackIfAbandoned(string $deliveryId): int
    {
        $row = $this->deliveredRow($deliveryId);

        if (null === $row) {
            $this->locks->removeIdle($deliveryId);

            return 0;
        }

        // Its files are kept, because the recovery of reviewer deliveries judges them by the same proof.
        if (null === $row['deliveredAt'] || $this->isExcluded($row)) {
            return 0;
        }

        $held = $this->locks->holdWhenNoConsumerIsAlive($deliveryId, $row['deliveredAt']);

        if (null === $held || [] === $held) {
            $this->locks->removeIdle($deliveryId);

            return 0;
        }

        return $this->handedBack($deliveryId, $row['storedAt'], $held);
    }

    // Null for a row that is gone or not delivered; a delivered_at that cannot be read in UTC at whole seconds, the way Doctrine stores it, stays null, so doubt never gives a row back.
    /**
     * @return array{body: string, headers: string, storedAt: string, deliveredAt: DateTimeImmutable|null}|null
     */
    private function deliveredRow(string $deliveryId): ?array
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT body, headers, delivered_at FROM %s WHERE id = ? AND queue_name = ? AND delivered_at IS NOT NULL', self::TABLE),
            [$deliveryId, self::QUEUE],
        );

        if (false === $row) {
            return null;
        }

        $storedAt = is_string($row['delivered_at']) ? $row['delivered_at'] : '';
        $format = $this->connection->getDatabasePlatform()->getDateTimeFormatString();

        try {
            $deliveredAt = DateTimeImmutable::createFromFormat('!'.$format, $storedAt, new DateTimeZone('UTC'));
            // Caught, because createFromFormat() throws on a NUL byte instead of failing, and one malformed row must not stop the judgement of the rest.
        } catch (ValueError) {
            $deliveredAt = false;
        }

        return [
            'body' => is_string($row['body']) ? $row['body'] : '',
            'headers' => is_string($row['headers']) ? $row['headers'] : '',
            'storedAt' => $storedAt,
            // Compared written back, because createFromFormat() rolls a day that does not exist, such as February 30, into the next month instead of failing.
            'deliveredAt' => false !== $deliveredAt && $deliveredAt->format($format) === $storedAt ? $deliveredAt : null,
        ];
    }

    // A message whose type cannot be read counts as excluded, so recovery never gives back what it cannot judge.
    /**
     * @param array{body: string, headers: string, storedAt: string, deliveredAt: DateTimeImmutable|null} $row
     */
    private function isExcluded(array $row): bool
    {
        $headers = $this->headersOf($row['headers']);

        if (null === $headers) {
            return true;
        }

        try {
            $message = $this->serializer->decode(['body' => $row['body'], 'headers' => $headers])->getMessage();
        } catch (MessageDecodingFailedException) {
            return true;
        }

        // Checked as well, because Messenger's PhpSerializer hands an undecodable body back wrapped instead of throwing.
        return $message instanceof MessageDecodingFailedException || array_any($this->excluded, static fn (string $class): bool => $message instanceof $class);
    }

    /**
     * @return array<string, string>|null
     */
    private function headersOf(string $json): ?array
    {
        try {
            $decoded = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return null;
        }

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

    // Only the delivery recovery judged is given back: the update matches its delivered_at, so a row redelivered or settled meanwhile is left as it is.
    /**
     * @param list<HeldDelivery> $held
     */
    private function handedBack(string $deliveryId, string $storedAt, array $held): int
    {
        try {
            $given = (int) $this->connection->executeStatement(
                sprintf('UPDATE %s SET delivered_at = NULL WHERE id = ? AND queue_name = ? AND delivered_at = ?', self::TABLE),
                [$deliveryId, self::QUEUE, $storedAt],
            );
        } catch (Exception $failure) {
            array_map(static fn (HeldDelivery $probe) => $probe->close(), $held);

            throw $failure;
        }

        array_map(static fn (HeldDelivery $probe) => $probe->release(), $held);

        return min($given, 1);
    }
}
