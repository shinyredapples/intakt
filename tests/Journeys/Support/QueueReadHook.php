<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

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
use Override;

// Lets a test act at the moment the journey's presence query finds a message, because a worker released on a timer, a service lookup or any other read of the queue (a count answers even on an empty queue) would let a journey that never waits for the queue to drain pass.
final readonly class QueueReadHook implements Middleware
{
    // Kept here, not in InstanceDatabase, because the forced-order tests run this hook on a main whose InstanceDatabase has no presence query.
    public const string PRESENCE_QUERY = 'SELECT 1 FROM messenger_messages WHERE queue_name = ? LIMIT 1';

    /**
     * @param Closure(): void $onMessagesSeen
     */
    public function __construct(private Closure $onMessagesSeen)
    {
    }

    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->presenceQueries(...)) extends AbstractDriverMiddleware {
            /**
             * @param Closure(Connection): Connection $watch
             */
            public function __construct(Driver $driver, private readonly Closure $watch)
            {
                parent::__construct($driver);
            }

            #[Override]
            public function connect(array $params): Connection
            {
                return ($this->watch)(parent::connect($params));
            }
        };
    }

    private function presenceQueries(Connection $connection): Connection
    {
        return new class($connection, $this->watched(...)) extends AbstractConnectionMiddleware {
            /**
             * @param Closure(Result): Result $watch
             */
            public function __construct(Connection $connection, private readonly Closure $watch)
            {
                parent::__construct($connection);
            }

            #[Override]
            public function prepare(string $sql): Statement
            {
                $statement = parent::prepare($sql);

                if (QueueReadHook::PRESENCE_QUERY !== $sql) {
                    return $statement;
                }

                return new class($statement, $this->watch) extends AbstractStatementMiddleware {
                    /**
                     * @param Closure(Result): Result $watch
                     */
                    public function __construct(Statement $statement, private readonly Closure $watch)
                    {
                        parent::__construct($statement);
                    }

                    #[Override]
                    public function execute(): Result
                    {
                        return ($this->watch)(parent::execute());
                    }
                };
            }
        };
    }

    // The cursor is freed before the hook runs so the hook's own writes never wait on this read's SQLite lock.
    private function watched(Result $result): Result
    {
        return new class($result, $this->onMessagesSeen) extends AbstractResultMiddleware {
            /**
             * @param Closure(): void $onMessagesSeen
             */
            public function __construct(Result $result, private readonly Closure $onMessagesSeen)
            {
                parent::__construct($result);
            }

            #[Override]
            public function fetchOne(): mixed
            {
                $answer = parent::fetchOne();

                if (false !== $answer) {
                    $this->free();
                    ($this->onMessagesSeen)();
                }

                return $answer;
            }
        };
    }
}
