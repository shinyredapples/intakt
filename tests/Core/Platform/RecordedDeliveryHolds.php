<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Platform;

use Doctrine\DBAL\Connection;
use Intakt\Core\Platform\Contract\AbandonedDeliveryHolds;
use RuntimeException;

// Records each hold the recovery asks to end, with whether the queue's transaction was open, and fails on request, so a test sees both the call and the rollback around it.
final class RecordedDeliveryHolds implements AbandonedDeliveryHolds
{
    /** @var list<array{class-string, string, bool}> */
    public array $ended = [];

    public function __construct(
        private readonly bool $fails = false,
    ) {
    }

    public static function failing(): self
    {
        return new self(fails: true);
    }

    public function endHoldsOf(object $message, string $deliveryId, Connection $queue): void
    {
        $this->ended[] = [$message::class, $deliveryId, $queue->isTransactionActive()];

        if ($this->fails) {
            throw new RuntimeException('The hold could not be ended.');
        }
    }
}
