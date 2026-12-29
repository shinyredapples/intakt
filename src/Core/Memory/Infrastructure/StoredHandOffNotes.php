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

    #[Override]
    public function keep(HandOffNote $note): void
    {
        if ($this->replaced($note) || (!$this->isHeldByALaterRun($note) && $this->added($note))) {
            $this->deleteTheRowUnderTheName($note);
        }
    }

    // None beside a later row under the name, because the release before then wrote about the task during a rollback and this note is outdated.
    #[Override]
    public function of(string $project, int $task): ?HandOffNote
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT note, conversation, run_number FROM %1$s kept WHERE project = ? AND task = ? AND NOT EXISTS (SELECT 1 FROM %1$s named WHERE named.project = ? AND named.task = kept.task AND named.run_number > kept.run_number)', HandOffNoteRecord::TABLE),
            [HandOffNoteRecord::projectKey($project), $task, $project],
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
            sprintf('UPDATE %s SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?', HandOffNoteRecord::TABLE),
            [$this->storedForm($note), $note->conversation->toRfc4122(),$note->runNumber, HandOffNoteRecord::projectKey($note->project), $note->task, $note->runNumber],
            [Types::JSON],
        );
    }

    // One value for both, because the text is true only for its head.
    /**
     * @return array{text: string, head: string|null}
     */
    private function storedForm(HandOffNote $note): array
    {
        return ['text' => $note->text, 'head' => $note->head];
    }

    // Asked of the row and not of(), because a dropped note is not read but its run still counts.
    private function isHeldByALaterRun(HandOffNote $note): bool
    {
        return false !== $this->connection->fetchOne(
            sprintf('SELECT run_number FROM %s WHERE project = ? AND task = ? AND run_number > ?', HandOffNoteRecord::TABLE),
            [HandOffNoteRecord::projectKey($note->project), $note->task, $note->runNumber],
        );
    }

    // Replaced once more after a conflict, because another run may write the task's row before the insert, and enough, because no run deletes a row with a digest key; plain statements, because MySQL and MariaDB refuse ON CONFLICT.
    private function added(HandOffNote $note): bool
    {
        try {
            $this->connection->insert(
                HandOffNoteRecord::TABLE,
                ['project' => HandOffNoteRecord::projectKey($note->project), 'task' => $note->task, 'note' => $this->storedForm($note), 'conversation' => $note->conversation->toRfc4122(), 'run_number' => $note->runNumber],
                ['note' => Types::JSON],
            );

            return true;
        } catch (UniqueConstraintViolationException) {
            return $this->replaced($note);
        }
    }

    // Deleted, because the release before would start a build from that older note after a rollback; a later row of this very name stays, because it is what hides this note in of(). REPLACE tells the spellings apart, because it matches letter case on all four databases and the column's comparison does not.
    private function deleteTheRowUnderTheName(HandOffNote $note): void
    {
        $this->connection->executeStatement(
            sprintf("DELETE FROM %s WHERE project = ? AND task = ? AND (run_number <= ? OR REPLACE(project, ?, '') <> '')", HandOffNoteRecord::TABLE),
            [$note->project, $note->task, $note->runNumber, $note->project],
        );
    }

    // None for a dropped note or a row of another shape, because a build can start without a note but not from one nobody can read.
    /**
     * @param array<string, mixed> $row
     */
    private function noteIn(string $project, int $task, array $row): ?HandOffNote
    {
        $stored = is_string($row['note'] ?? null) ? json_decode($row['note'], true) : null;
        // The text alone in a row of the release before, which stored no head.
        $stored = is_string($stored) ? ['text' => $stored] : $stored;
        $text = is_array($stored) ? $stored['text'] ?? null : null;
        $head = is_array($stored) ? $stored['head'] ?? null : null;
        $conversation = $row['conversation'] ?? null;

        return is_string($text) && '' !== $text && is_string($conversation) && UuidV7::isValid($conversation) && is_numeric($row['run_number']) ? new HandOffNote($project, $task, $text, new UuidV7($conversation), (int) $row['run_number'], is_string($head) ? $head : null) : null;
    }
}
