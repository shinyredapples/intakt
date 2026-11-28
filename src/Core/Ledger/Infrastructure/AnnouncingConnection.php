<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Only commit and rollback are watched, because DBAL calls them at the driver only for the outermost transaction; savepoint statements are left to the database, whose rows the commit check reads.
#[Exclude]
final class AnnouncingConnection extends AbstractConnectionMiddleware
{
    public function __construct(Connection $connection, private readonly LedgerAnnouncements $announcements)
    {
        parent::__construct($connection);
    }

    // The held events are taken before the commit, so a commit the database refuses leaves none behind to announce later.
    #[Override]
    public function commit(): void
    {
        try {
            $stored = $this->announcements->storedOfHeld();
        } catch (FailedCommitCheckMustBeUndone $failure) {
            // The database would turn this commit into a silent rollback, so the rollback is made here and the caller is told.
            parent::rollBack();

            throw $failure;
        }

        parent::commit();
        $this->announcements->announceCommitted($stored);
    }

    #[Override]
    public function rollBack(): void
    {
        $this->announcements->dropHeld();
        parent::rollBack();
    }
}
