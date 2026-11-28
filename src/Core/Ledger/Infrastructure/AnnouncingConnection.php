<?php

declare(strict_types=1);

namespace Intakt\Core\Ledger\Infrastructure;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final class AnnouncingConnection extends AbstractConnectionMiddleware
{
    // A text or a name in double quotes, back ticks, square brackets or single quotes, where a doubled quote stands for one: SQLite and PostgreSQL accept these.
    private const string QUOTED = '"(?:[^"]|"")*"|`(?:[^`]|``)*`|\[[^\]]*\]|\'(?:[^\']|\'\')*\'';

    // Every form of a name a caller may write for its own savepoint besides the ones DBAL sends for a nested transaction: a bare name (also non-ASCII) or a quoted one.
    private const string NAME = '("(?:[^"]|"")+"|`(?:[^`]|``)+`|\[[^\]]+\]|\'(?:[^\']|\'\')+\'|[^\s;"`\'\[\]]+)';
    private const string CREATED = '/^\s*SAVEPOINT\s+'.self::NAME.'\s*;?\s*$/is';
    private const string RELEASED = '/^\s*RELEASE\s+(?:SAVEPOINT\s+)?'.self::NAME.'\s*;?\s*$/is';
    private const string ROLLED_BACK_TO = '/^\s*ROLLBACK\s+(?:(?:WORK|TRANSACTION)\s+)?TO\s+(?:SAVEPOINT\s+)?'.self::NAME.'\s*;?\s*$/is';
    private const string SAVEPOINT_WORD = '/\b(?:SAVEPOINT|RELEASE|ROLLBACK)\b/i';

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
        $this->followSavepoints($sql);

        return $affected;
    }

    #[Override]
    public function query(string $sql): Result
    {
        $result = parent::query($sql);
        $this->followSavepoints($sql);

        return $result;
    }

    // Dropped before it runs, because the statement's effect comes only with its execution, which this connection does not see.
    #[Override]
    public function prepare(string $sql): Statement
    {
        if ($this->mayTouchSavepoints($this->withoutComments($sql))) {
            $this->announcements->savepointStatementUnread();
        }

        return parent::prepare($sql);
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

    // A statement that names a savepoint keyword in a form not read here (several statements in one, a full rollback) drops every held event: a missing row comes back with a reload, while a row announced but never stored would stay on the page.
    private function followSavepoints(string $sql): void
    {
        $statement = $this->withoutComments($sql);

        if (1 === preg_match(self::CREATED, $statement, $name)) {
            $this->announcements->savepointCreated($this->unquoted($name[1]));
        } elseif (1 === preg_match(self::RELEASED, $statement, $name)) {
            $this->announcements->savepointReleased($this->unquoted($name[1]));
        } elseif (1 === preg_match(self::ROLLED_BACK_TO, $statement, $name)) {
            $this->announcements->rolledBackTo($this->unquoted($name[1]));
        } elseif ($this->mayTouchSavepoints($statement)) {
            $this->announcements->savepointStatementUnread();
        }
    }

    // Each comment becomes a space, as the database reads it; quoted parts are kept whole, because a comment mark inside them is text.
    private function withoutComments(string $sql): string
    {
        return preg_replace_callback(
            '/('.self::QUOTED.')|--[^\n]*|\/\*.*?(?:\*\/|\z)/s',
            static fn (array $part): string => '' !== ($part[1] ?? '') ? $part[1] : ' ',
            $sql,
        ) ?? $sql;
    }

    private function mayTouchSavepoints(string $statement): bool
    {
        return 1 === preg_match(self::SAVEPOINT_WORD, preg_replace('/'.self::QUOTED.'/s', ' ', $statement) ?? $statement);
    }

    private function unquoted(string $name): string
    {
        return match ($name[0]) {
            '"', '`', "'" => str_replace($name[0].$name[0], $name[0], substr($name, 1, -1)),
            '[' => substr($name, 1, -1),
            default => $name,
        };
    }
}
