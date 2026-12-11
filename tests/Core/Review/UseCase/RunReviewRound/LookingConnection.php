<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Closure;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Statement;

final class LookingConnection extends AbstractConnectionMiddleware
{
    private bool $looked = false;

    /**
     * @param Closure(): mixed $meanwhile
     */
    public function __construct(Connection $connection, private readonly string $table, private readonly Closure $meanwhile)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        if ($this->looked || !str_starts_with($sql, 'SELECT') || !str_contains($sql, ' '.$this->table.' ')) {
            return parent::prepare($sql);
        }

        $this->looked = true;

        return new LookingStatement(parent::prepare($sql), $this->meanwhile);
    }

    // Before the empty write with which a transaction takes SQLite's write lock ahead of its first read, because after it the other writer would wait for this one in the same process; on SQLite that is the last moment another round can commit before this one looks.
    public function exec(string $sql): int|string
    {
        if (!$this->looked && str_starts_with($sql, 'UPDATE '.$this->table.' ')) {
            $this->looked = true;
            ($this->meanwhile)();
        }

        return parent::exec($sql);
    }
}
