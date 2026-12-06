<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Infrastructure;

use Closure;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

// Lets a test put a competing turn's writes between a store's own statements, because only that order shows a lost race.
final class InterleavedInsertConnection extends Connection
{
    // Runs once, before the next insert, so the competing turn's own insert does not run it again.
    public ?Closure $beforeInsert = null;
    public ?Closure $afterConflict = null;

    public function insert(string $table, array $data, array $types = []): int|string
    {
        $beforeInsert = $this->beforeInsert;
        $this->beforeInsert = null;
        $beforeInsert?->__invoke();

        try {
            return parent::insert($table, $data, $types);
        } catch (UniqueConstraintViolationException $conflict) {
            $this->afterConflict?->__invoke();

            throw $conflict;
        }
    }
}
