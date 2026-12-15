<?php

declare(strict_types=1);

namespace Intakt\Core\Platform\Contract;

use Doctrine\DBAL\Connection;

// A module whose messages hold work of their own beside the delivery ends that hold here, because only the recovery knows which delivery it proved abandoned and Platform knows no module's message.
interface AbandonedDeliveryHolds
{
    // Called inside the transaction that gives the delivery back, on the queue's own connection, so the hold ends exactly when the delivery does; a throw rolls both back.
    public function endHoldsOf(object $message, string $deliveryId, Connection $queue): void;
}
