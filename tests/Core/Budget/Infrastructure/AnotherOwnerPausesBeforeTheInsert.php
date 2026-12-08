<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Budget\Infrastructure;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Doctrine\DBAL\Driver\Statement;
use SensitiveParameter;

// Runs the other owner's insert on the same connection just before this one's, which is what a read-committed engine shows when the other command commits between this one's update and its insert; SQLite's single writer would otherwise keep that interleaving from happening.
// The optional second write runs before the update that follows the lost insert, as a resume committing in that gap would.
final readonly class AnotherOwnerPausesBeforeTheInsert implements Middleware
{
    public function __construct(private string $write, private ?string $beforeTheNextUpdate = null)
    {
    }

    public function wrap(Driver $driver): Driver
    {
        return new class($driver, $this->write, $this->beforeTheNextUpdate) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly string $write, private readonly ?string $beforeTheNextUpdate)
            {
                parent::__construct($driver);
            }

            public function connect(#[SensitiveParameter] array $params): Connection
            {
                return new class(parent::connect($params), $this->write, $this->beforeTheNextUpdate) extends AbstractConnectionMiddleware {
                    private bool $written = false;

                    private ?string $pending = null;

                    public function __construct(Connection $connection, private readonly string $write, private readonly ?string $beforeTheNextUpdate)
                    {
                        parent::__construct($connection);
                    }

                    public function prepare(string $sql): Statement
                    {
                        if (!$this->written && str_starts_with($sql, 'INSERT INTO budget_owner_hold')) {
                            $this->written = true;
                            $this->pending = $this->beforeTheNextUpdate;
                            parent::exec($this->write);
                        }

                        if (null !== $this->pending && str_starts_with($sql, 'UPDATE budget_owner_hold')) {
                            parent::exec($this->pending);
                            $this->pending = null;
                        }

                        return parent::prepare($sql);
                    }
                };
            }
        };
    }
}
