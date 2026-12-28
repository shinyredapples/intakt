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
    public function __construct(
        private Connection $connection,
    ) {
    }

    // Replaced once more after a conflict, because another run may write the task's row before the insert, and enough, because no run deletes a row; plain statements, because MySQL and MariaDB refuse ON CONFLICT.
    #[Override]
    public function keep(HandOffNote $note): void
    {
        if ($this->replaced($note) || $this->isHeldByALaterRun($note)) {
            return;
        }

        try {
            $this->connection->insert(
                HandOffNoteRecord::TABLE,
                ['project' => $note->project, 'task' => $note->task, 'project_key' => HandOffNoteRecord::projectKey($note->project), 'note' => $note->text, 'conversation' => $note->conversation->toRfc4122(), 'run_number' => $note->runNumber],
                ['note' => Types::JSON],
            );
        } catch (UniqueConstraintViolationException) {
            $this->replaced($note);
        }
    }

    #[Override]
    public function of(string $project, int $task): ?HandOffNote
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT note, conversation, run_number FROM %s WHERE project = ? AND task = ? AND project_key = ?', HandOffNoteRecord::TABLE),
            [$project, $task, HandOffNoteRecord::projectKey($project)],
        );

        return false === $row ? null : $this->noteIn($project, $task, $row);
    }

    // Emptied and not deleted, because the run number must stay to refuse the note of an older run that stops later.
    #[Override]
    public function drop(string $project, int $task, int $runNumber): void
    {
        $this->keep(new HandOffNote($project, $task, '', new UuidV7(), $runNumber));
    }

    private function replaced(HandOffNote $note): bool
    {
        return 0 < $this->connection->executeStatement(
            sprintf('UPDATE %s SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND project_key = ? AND run_number <= ?', HandOffNoteRecord::TABLE),
            [$note->text, $note->conversation->toRfc4122(), $note->runNumber, $note->project, $note->task, HandOffNoteRecord::projectKey($note->project), $note->runNumber],
            [Types::JSON],
        );
    }

    // Asked of the row and not of(), because a dropped note is not read but its run still counts.
    private function isHeldByALaterRun(HandOffNote $note): bool
    {
        return false !== $this->connection->fetchOne(
            sprintf('SELECT run_number FROM %s WHERE project = ? AND task = ? AND project_key = ? AND run_number > ?', HandOffNoteRecord::TABLE),
            [$note->project, $note->task, HandOffNoteRecord::projectKey($note->project), $note->runNumber],
        );
    }

    // None for a dropped note or a row of another shape, because a build can start without a note but not from one nobody can read.
    /**
     * @param array<string, mixed> $row
     */
    private function noteIn(string $project, int $task, array $row): ?HandOffNote
    {
        $text = is_string($row['note'] ?? null) ? json_decode($row['note']) : null;
        $conversation = $row['conversation'] ?? null;

        return is_string($text) && '' !== $text && is_string($conversation) && UuidV7::isValid($conversation) && is_numeric($row['run_number']) ? new HandOffNote($project, $task, $text, new UuidV7($conversation), (int) $row['run_number']) : null;
    }
}
