<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Memory\Domain\HandOffNoteRecord;
use Override;
use Symfony\Component\Uid\UuidV7;

final readonly class StoredHandOffNotes implements HandOffNotes
{
    private const int TRIES = 3;

    public function __construct(
        private Connection $connection,
    ) {
    }

    // Tried again when the insert meets the key, because another run may write its note before the insert and drop it before the next update; plain statements, because MySQL and MariaDB refuse ON CONFLICT.
    #[Override]
    public function keep(HandOffNote $note): void
    {
        for ($try = 1; !$this->replaced($note); ++$try) {
            try {
                $this->connection->insert(
                    HandOffNoteRecord::TABLE,
                    ['project' => $note->project, 'task' => $note->task, 'note' => $note->text, 'conversation' => $note->conversation->toRfc4122(), 'run_number' => $note->runNumber],
                    ['note' => Types::JSON],
                );

                return;
            } catch (UniqueConstraintViolationException $conflict) {
                if ($this->isHeldByALaterRun($note)) {
                    return;
                }

                if (self::TRIES === $try) {
                    throw $conflict;
                }
            }
        }
    }

    #[Override]
    public function of(string $project, int $task): ?HandOffNote
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT note, conversation, run_number FROM %s WHERE project = ? AND task = ?', HandOffNoteRecord::TABLE),
            [$project, $task],
        );

        return false === $row ? null : $this->noteIn($project, $task, $row);
    }

    #[Override]
    public function drop(string $project, int $task, int $runNumber): void
    {
        $this->connection->executeStatement(sprintf('DELETE FROM %s WHERE project = ? AND task = ? AND run_number <= ?', HandOffNoteRecord::TABLE), [$project, $task, $runNumber]);
    }

    private function replaced(HandOffNote $note): bool
    {
        return 0 < $this->connection->executeStatement(
            sprintf('UPDATE %s SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?', HandOffNoteRecord::TABLE),
            [$note->text, $note->conversation->toRfc4122(), $note->runNumber, $note->project, $note->task, $note->runNumber],
            [Types::JSON],
        );
    }

    private function isHeldByALaterRun(HandOffNote $note): bool
    {
        return ($this->of($note->project, $note->task)->runNumber ?? -1) > $note->runNumber;
    }

    // None for a row of another shape, because a build can start without a note but not from one nobody can read.
    /**
     * @param array<string, mixed> $row
     */
    private function noteIn(string $project, int $task, array $row): ?HandOffNote
    {
        $text = is_string($row['note'] ?? null) ? json_decode($row['note']) : null;
        $conversation = $row['conversation'] ?? null;

        return is_string($text) && is_string($conversation) && UuidV7::isValid($conversation) && is_numeric($row['run_number']) ? new HandOffNote($project, $task, $text, new UuidV7($conversation), (int) $row['run_number']) : null;
    }
}
