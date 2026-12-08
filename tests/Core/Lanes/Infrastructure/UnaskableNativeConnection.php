<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Connection;
use stdClass;

// Stands for a driver whose handle cannot say whether a transaction is open, because only such a handle reaches the refusal for unknown drivers.
final class UnaskableNativeConnection extends Connection
{
    public function getNativeConnection(): object
    {
        return new stdClass();
    }
}
