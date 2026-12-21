<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Domain\RoundReviewer;
use Override;
use PDOException;

// Refuses the first lookups of a reviewer that take no row lock, as SQLite does while another connection holds the database, so a redelivery's read before its store meets the lock the store would.
final class LockedFirstLookups extends EntityManagerDecorator
{
    public private(set) int $refused = 0;

    public function __construct(EntityManagerInterface $wrapped, private readonly int $times)
    {
        parent::__construct($wrapped);
    }

    #[Override]
    public function find(string $className, mixed $id, LockMode|int|null $lockMode = LockMode::NONE, ?int $lockVersion = null): ?object
    {
        if (RoundReviewer::class === $className && LockMode::PESSIMISTIC_WRITE !== $lockMode && $this->refused < $this->times) {
            ++$this->refused;

            throw new LockWaitTimeoutException(Exception::new(new PDOException('SQLSTATE[HY000]: General error: 5 database is locked')), null);
        }

        return parent::find($className, $id, $lockMode, $lockVersion);
    }
}
