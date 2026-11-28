<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Override;
use SensitiveParameter;

// Exists because SQLite never refuses a rollback to a savepoint it just created, while a database whose connection broke does.
final readonly class RefuseRollbackToSavepoint implements Middleware
{
    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            #[Override]
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    #[Override]
                    public function exec(string $sql): int|string
                    {
                        if (str_starts_with(strtoupper($sql), 'ROLLBACK TO')) {
                            // A statement the driver refuses, so the failure is the driver's own exception.
                            return parent::exec('SELECT * FROM a_table_that_does_not_exist');
                        }

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
