<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use stdClass;

// Stands in for a driver whose own connection is neither PDO nor the native pgsql driver's, because only such a driver leaves Doctrine's count as the sole word on an open transaction.
final class UnaskableNativeConnection extends AbstractConnectionMiddleware
{
    public function getNativeConnection(): object
    {
        return new stdClass();
    }
}
