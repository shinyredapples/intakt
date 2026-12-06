<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractResultMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;

// Lets a test act at the moment a connection sees messages on the queue, because a worker released on a timer or on a service lookup would let a journey that never reads the queue pass.
final readonly class QueueReadHook implements Middleware
{
    public const string QUEUE_TABLE = 'messenger_messages';

    /**
     * @param Closure(): void $onMessagesSeen
     */
    public function __construct(private Closure $onMessagesSeen)
    {
    }

    #[Override]
    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->readsOfTheQueue(...)) extends AbstractDriverMiddleware {
            /**
             * @param Closure(DriverConnection): DriverConnection $watch
             */
            public function __construct(Driver $driver, private readonly Closure $watch)
            {
                parent::__construct($driver);
            }

            #[Override]
            public function connect(array $params): DriverConnection
            {
                return ($this->watch)(parent::connect($params));
            }
        };
    }

    private function readsOfTheQueue(DriverConnection $connection): DriverConnection
    {
        return new class($connection, $this->watched(...)) extends AbstractConnectionMiddleware {
            /**
             * @param Closure(Result): Result $watch
             */
            public function __construct(DriverConnection $connection, private readonly Closure $watch)
            {
                parent::__construct($connection);
            }

            #[Override]
            public function prepare(string $sql): Statement
            {
                $statement = parent::prepare($sql);

                if (!str_contains($sql, QueueReadHook::QUEUE_TABLE)) {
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

            #[Override]
            public function query(string $sql): Result
            {
                $result = parent::query($sql);

                return str_contains($sql, QueueReadHook::QUEUE_TABLE) ? ($this->watch)($result) : $result;
            }
        };
    }

    // Only the reads that return the whole answer at once, because freeing the cursor before the hook runs would cut a row-by-row read short; it is freed so the hook's own writes never wait on this read's SQLite lock.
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
                return $this->seen(parent::fetchOne());
            }

            #[Override]
            public function fetchAllNumeric(): array
            {
                return $this->seen(parent::fetchAllNumeric());
            }

            #[Override]
            public function fetchAllAssociative(): array
            {
                return $this->seen(parent::fetchAllAssociative());
            }

            #[Override]
            public function fetchFirstColumn(): array
            {
                return $this->seen(parent::fetchFirstColumn());
            }

            /**
             * @template T
             *
             * @param T $answer
             *
             * @return T
             */
            private function seen(mixed $answer): mixed
            {
                if (false !== $answer && [] !== $answer) {
                    $this->free();
                    ($this->onMessagesSeen)();
                }

                return $answer;
            }
        };
    }
}
