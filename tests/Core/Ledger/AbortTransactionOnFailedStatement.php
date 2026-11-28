<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Ledger;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;
use SensitiveParameter;

// Exists because the tests run on SQLite, which keeps a transaction usable after a failed statement, while PostgreSQL aborts it until a rollback to a savepoint and silently turns its commit into a rollback.
final readonly class AbortTransactionOnFailedStatement implements Middleware
{
    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new class($driver) extends AbstractDriverMiddleware {
            #[Override]
            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params)) extends AbstractConnectionMiddleware {
                    private bool $aborted = false;

                    #[Override]
                    public function prepare(string $sql): Statement
                    {
                        try {
                            return parent::prepare($sql);
                        } catch (Exception $failure) {
                            $this->aborted = true;

                            throw $failure;
                        }
                    }

                    #[Override]
                    public function query(string $sql): Result
                    {
                        try {
                            return parent::query($sql);
                        } catch (Exception $failure) {
                            $this->aborted = true;

                            throw $failure;
                        }
                    }

                    #[Override]
                    public function exec(string $sql): int|string
                    {
                        if (str_starts_with(strtoupper($sql), 'ROLLBACK TO')) {
                            $this->aborted = false;
                        }

                        return parent::exec($sql);
                    }

                    #[Override]
                    public function commit(): void
                    {
                        if ($this->aborted) {
                            $this->aborted = false;
                            parent::rollBack();

                            return;
                        }

                        parent::commit();
                    }

                    #[Override]
                    public function rollBack(): void
                    {
                        $this->aborted = false;
                        parent::rollBack();
                    }
                };
            }
        };
    }
}
