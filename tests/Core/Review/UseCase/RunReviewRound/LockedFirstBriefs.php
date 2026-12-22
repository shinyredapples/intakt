<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\RunReviewRound;

use Doctrine\DBAL\Driver\PDO\Exception;
use Doctrine\DBAL\Exception\LockWaitTimeoutException;
use Doctrine\DBAL\LockMode;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\Domain\ChangeFindings;
use Override;
use PDOException;

// Refuses the first reads of a change's findings that take no row lock, which only a brief makes, as SQLite does while another connection holds the database; a class named with it is refused once right after such a brief, so the step that follows meets the same lock.
final class LockedFirstBriefs extends EntityManagerDecorator
{
    public private(set) int $refused = 0;

    /**
     * @param class-string|null $refusedNext
     */
    public function __construct(EntityManagerInterface $wrapped, private readonly int $times, private ?string $refusedNext = null)
    {
        parent::__construct($wrapped);
    }

    #[Override]
    public function find(string $className, mixed $id, LockMode|int|null $lockMode = LockMode::NONE, ?int $lockVersion = null): ?object
    {
        if (ChangeFindings::class === $className && LockMode::PESSIMISTIC_WRITE !== $lockMode && $this->refused < $this->times) {
            ++$this->refused;

            throw $this->locked();
        }

        if (0 < $this->refused && $className === $this->refusedNext) {
            $this->refusedNext = null;

            throw $this->locked();
        }

        return parent::find($className, $id, $lockMode, $lockVersion);
    }

    public function hasRefusedTheNextStep(): bool
    {
        return null === $this->refusedNext;
    }

    private function locked(): LockWaitTimeoutException
    {
        return new LockWaitTimeoutException(Exception::new(new PDOException('SQLSTATE[HY000]: General error: 5 database is locked')), null);
    }
}
