<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain\Fixtures;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use RuntimeException;
use SensitiveParameter;

// Stands between Doctrine and the test's real database as a server the test can restart or stop: a connection opened before either one fails every statement from then on, because that is what a client sees on every engine, and SQLite has no server of its own to restart.
final class RestartableDatabaseServer implements Middleware
{
    public const string GONE = 'The database server has gone away.';

    private int $starts = 1;

    private bool $runs = true;

    public function restart(): void
    {
        ++$this->starts;
    }

    public function stop(): void
    {
        $this->runs = false;
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->assertKnows(...), fn (): int => $this->starts) extends AbstractDriverMiddleware {
            /**
             * @param Closure(int): void $assertKnows
             * @param Closure(): int     $currentStart
             */
            public function __construct(Driver $driver, private readonly Closure $assertKnows, private readonly Closure $currentStart)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                $openedAt = ($this->currentStart)();
                $assertAlive = fn () => ($this->assertKnows)($openedAt);
                $assertAlive();

                return new class(parent::connect($params), $assertAlive) extends AbstractConnectionMiddleware {
                    /**
                     * @param Closure(): void $assertAlive
                     */
                    public function __construct(Connection $connection, private readonly Closure $assertAlive)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        ($this->assertAlive)();

                        return parent::prepare($sql);
                    }

                    public function query(string $sql): Result
                    {
                        ($this->assertAlive)();

                        return parent::query($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        ($this->assertAlive)();

                        return parent::exec($sql);
                    }
                };
            }
        };
    }

    private function assertKnows(int $openedAt): void
    {
        if (!$this->runs || $openedAt !== $this->starts) {
            throw new RuntimeException(self::GONE);
        }
    }
}
