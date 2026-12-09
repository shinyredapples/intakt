<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

// Counts the reader's statements and lets another owner commit once the first read of the overrides has its rows, so a store that reads its windows in two statements sees that write in the second one.
final class AnotherOwnerOverridesAfterTheFirstRead implements Middleware
{
    public private(set) int $statements = 0;

    private bool $written = false;

    public function __construct(private readonly Closure $write)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly AnotherOwnerOverridesAfterTheFirstRead $owner)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->owner) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly AnotherOwnerOverridesAfterTheFirstRead $owner)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $owner = $this->owner;

                        return new class(parent::prepare($sql), $owner, $owner->counted($sql)) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly AnotherOwnerOverridesAfterTheFirstRead $owner, private readonly bool $readsOverrides)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                $result = parent::execute();

                                return $this->readsOverrides ? $this->owner->writingAfterTheRows($result) : $result;
                            }
                        };
                    }

                    public function query(string $sql): Result
                    {
                        $result = parent::query($sql);

                        return $this->owner->counted($sql) ? $this->owner->writingAfterTheRows($result) : $result;
                    }
                };
            }
        };
    }

    public function counted(string $sql): bool
    {
        ++$this->statements;

        return str_starts_with($sql, 'SELECT') && str_contains($sql, 'budget_ceiling_override');
    }

    public function writingAfterTheRows(Result $result): Result
    {
        return new class($result, $this) extends AbstractResultMiddleware {
            public function __construct(Result $result, private readonly AnotherOwnerOverridesAfterTheFirstRead $owner)
            {
                parent::__construct($result);
            }

            public function fetchAssociative(): array|false
            {
                $row = parent::fetchAssociative();
                if (false === $row) {
                    $this->owner->writeOnce();
                }

                return $row;
            }

            public function fetchNumeric(): array|false
            {
                $row = parent::fetchNumeric();
                if (false === $row) {
                    $this->owner->writeOnce();
                }

                return $row;
            }

            public function fetchAllAssociative(): array
            {
                $rows = parent::fetchAllAssociative();
                $this->owner->writeOnce();

                return $rows;
            }

            public function fetchAllNumeric(): array
            {
                $rows = parent::fetchAllNumeric();
                $this->owner->writeOnce();

                return $rows;
            }

            public function fetchFirstColumn(): array
            {
                $rows = parent::fetchFirstColumn();
                $this->owner->writeOnce();

                return $rows;
            }
        };
    }

    public function writeOnce(): void
    {
        if ($this->written) {
            return;
        }

        $this->written = true;
        ($this->write)();
    }
}
