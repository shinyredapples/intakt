<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class AnnouncingConnection extends AbstractConnectionMiddleware
{
    // Every form SQLite and PostgreSQL accept, because a caller may write its own savepoint besides the ones DBAL sends for a nested transaction: a bare name (also non-ASCII), or one quoted with double quotes, back ticks, square brackets or single quotes, where a doubled quote stands for one.
    private const string NAME = '("(?:[^"]|"")+"|`(?:[^`]|``)+`|\[[^\]]+\]|\'(?:[^\']|\'\')+\'|[^\s;"`\'\[\]]+)';
    private const string CREATED = '/^\s*SAVEPOINT\s+'.self::NAME.'\s*;?\s*$/is';
    private const string RELEASED = '/^\s*RELEASE\s+(?:SAVEPOINT\s+)?'.self::NAME.'\s*;?\s*$/is';
    private const string ROLLED_BACK_TO = '/^\s*ROLLBACK\s+(?:(?:WORK|TRANSACTION)\s+)?TO\s+(?:SAVEPOINT\s+)?'.self::NAME.'\s*;?\s*$/is';

    public function __construct(Connection $connection, private readonly LedgerAnnouncements $announcements)
    {
        parent::__construct($connection);
    }

    #[Override]
    public function beginTransaction(): void
    {
        parent::beginTransaction();
        $this->announcements->transactionBegan();
    }

    // DBAL sends a nested transaction's savepoints as plain statements, so they are told apart here, after the database accepted them.
    #[Override]
    public function exec(string $sql): int|string
    {
        $affected = parent::exec($sql);

        if (1 === preg_match(self::CREATED, $sql, $name)) {
            $this->announcements->savepointCreated(self::unquoted($name[1]));
        } elseif (1 === preg_match(self::RELEASED, $sql, $name)) {
            $this->announcements->savepointReleased(self::unquoted($name[1]));
        } elseif (1 === preg_match(self::ROLLED_BACK_TO, $sql, $name)) {
            $this->announcements->rolledBackTo(self::unquoted($name[1]));
        }

        return $affected;
    }

    private static function unquoted(string $name): string
    {
        return match ($name[0]) {
            '"', '`', "'" => str_replace($name[0].$name[0], $name[0], substr($name, 1, -1)),
            '[' => substr($name, 1, -1),
            default => $name,
        };
    }

    // The listeners run here, inside the driver's commit while DBAL still counts the transaction as open: one that opened a transaction would get a savepoint, and one that threw would report a stored commit as failed. The History push catches its own failures and opens none.
    #[Override]
    public function commit(): void
    {
        try {
            parent::commit();
        } catch (Exception $failure) {
            // Dropped, because a commit that failed stored none of the held events.
            $this->announcements->rolledBack();

            throw $failure;
        }

        $this->announcements->committed();
    }

    #[Override]
    public function rollBack(): void
    {
        $this->announcements->rolledBack();
        parent::rollBack();
    }
}
