<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\UseCase\Drain;

use Closure;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

// Starts the deploy inside intakt:undrain's own delete of the drain, so a test sees whether the command still holds the deploy lock at that moment and not only before or after it.
final readonly class ADeployStartsDuringTheLift implements Middleware
{
    public function __construct(private Closure $deploy)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->deploy) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly Closure $deploy)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->deploy) extends AbstractConnectionMiddleware {
                    private bool $started = false;

                    public function __construct(Connection $connection, private readonly Closure $deploy)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        $this->deployBeforeTheLift($sql);

                        return parent::prepare($sql);
                    }

                    public function exec(string $sql): int|string
                    {
                        $this->deployBeforeTheLift($sql);

                        return parent::exec($sql);
                    }

                    private function deployBeforeTheLift(string $sql): void
                    {
                        if ($this->started || !str_starts_with($sql, 'DELETE FROM budget_owner_hold')) {
                            return;
                        }

                        $this->started = true;
                        ($this->deploy)();
                    }
                };
            }
        };
    }
}
