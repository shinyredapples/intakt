<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Intakt\Core\Review\UseCase\RunReviewRound\ReviewerPanels;

// For a ledger kept in memory, whose rounds have no stored reviewer, so none of them ended with its replaced head.
final readonly class NoStoredReviewers
{
    // The shipped query over empty tables in a database of their own, because a page test creates no schema and the end of an unjudged round would otherwise be read from tables a fresh database lacks.
    public static function panels(EntityManagerInterface $shipped): ReviewerPanels
    {
        $empty = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $empty->executeStatement('CREATE TABLE review_round (id BLOB PRIMARY KEY, state TEXT)');
        $empty->executeStatement('CREATE TABLE round_reviewer (round_id BLOB, state TEXT, failure TEXT)');

        return new ReviewerPanels(new EntityManager($empty, $shipped->getConfiguration()));
    }
}
