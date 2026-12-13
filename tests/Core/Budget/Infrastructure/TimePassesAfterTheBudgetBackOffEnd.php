<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

// Runs the passing of time once the end of the budget back-off has reached the database and before the transaction commits, because that is where a slow write lets the override expire.
final readonly class TimePassesAfterTheBudgetBackOffEnd implements Middleware
{
    public function __construct(private Closure $timePasses)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->timePasses) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly Closure $timePasses)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->timePasses) extends AbstractConnectionMiddleware {
                    public function __construct(Connection $connection, private readonly Closure $timePasses)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $statement = parent::prepare($sql);
                        if (!TimePassesAfterTheBudgetBackOffEnd::endsABackOff($sql)) {
                            return $statement;
                        }

                        return new class($statement, $this->timePasses) extends AbstractStatementMiddleware {
                            public function __construct(Statement $statement, private readonly Closure $timePasses)
                            {
                                parent::__construct($statement);
                            }

                            public function execute(): Result
                            {
                                $result = parent::execute();
                                ($this->timePasses)();

                                return $result;
                            }
                        };
                    }

                    public function exec(string $sql): int|string
                    {
                        $affected = parent::exec($sql);
                        if (TimePassesAfterTheBudgetBackOffEnd::endsABackOff($sql)) {
                            ($this->timePasses)();
                        }

                        return $affected;
                    }
                };
            }
        };
    }

    public static function endsABackOff(string $sql): bool
    {
        return str_starts_with($sql, 'UPDATE budget_shared_hold ');
    }
}
