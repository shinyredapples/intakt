<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

// Runs a callback in the driver before a commit or before a statement that starts with a given text, on every database, so a test can move a clock at the exact step it stalls in.
final readonly class BeforeADatabaseStep implements Middleware
{
    public const string COMMIT = 'COMMIT';

    /**
     * @param Closure(): void $run
     */
    private function __construct(
        private string $step,
        private Closure $run,
    ) {
    }

    /**
     * @param Closure(): void $run
     */
    public static function commit(Closure $run): self
    {
        return new self(self::COMMIT, $run);
    }

    /**
     * @param Closure(): void $run
     */
    public static function statementStartingWith(string $sql, Closure $run): self
    {
        return new self($sql, $run);
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->step, $this->run) extends AbstractDriverMiddleware {
            /**
             * @param Closure(): void $run
             */
            public function __construct(Driver $driver, private readonly string $step, private readonly Closure $run)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->step, $this->run) extends AbstractConnectionMiddleware {
                    /**
                     * @param Closure(): void $run
                     */
                    public function __construct(Connection $connection, private readonly string $step, private readonly Closure $run)
                    {
                        parent::__construct($connection);
                    }

                    public function commit(): void
                    {
                        $this->runBefore(BeforeADatabaseStep::COMMIT);
                        parent::commit();
                    }

                    public function prepare(string $sql): Statement
                    {
                        $this->runBefore($sql);

                        return parent::prepare($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        $this->runBefore($sql);

                        return parent::exec($sql);
                    }

                    private function runBefore(string $step): void
                    {
                        if (str_starts_with($step, $this->step)) {
                            ($this->run)();
                        }
                    }
                };
            }
        };
    }
}
