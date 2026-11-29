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

// Exists because SQLite never refuses to release the commit check's savepoint, while a database whose connection broke does.
final readonly class RefuseReleaseSavepoint implements Middleware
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
                        // Only the commit check's savepoint, because the ORM's flush inside the transaction releases one of its own.
                        if (str_starts_with(strtoupper($sql), 'RELEASE') && str_contains($sql, 'intakt_ledger_commit_check')) {
                            // A query the driver refuses, so the failure is the driver's own exception and a database that aborts on it does so.
                            parent::query('SELECT * FROM a_table_that_does_not_exist');
                        }

                        return parent::exec($sql);
                    }
                };
            }
        };
    }
}
