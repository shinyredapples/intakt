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

    // Refused also for a later run the release before recorded under this name during a rollback, because that run knows more about the task.
    #[Override]
    public function keep(HandOffNote $note): void
    {
        $named = $this->rowUnderTheNameOf($note);

        if (null !== $named && $named['project'] === $note->project && (int) $named['run_number'] > $note->runNumber) {
            return;
        }

        if ($this->written($note) && null !== $named) {
            $this->retire($named, $note);
        }
    }

    // None when the release before wrote about the task during a rollback, because this note is then outdated and the row under the name can be about another spelling's project; the migration's copy has the conversation of the row it was made from.
    #[Override]
    public function of(string $project, int $task): ?HandOffNote
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT note, conversation, run_number FROM %1$s kept WHERE project = ? AND task = ? AND NOT EXISTS (SELECT 1 FROM %1$s named WHERE named.project = ? AND named.task = kept.task AND named.run_number >= kept.run_number AND named.conversation <> kept.conversation)', HandOffNoteRecord::TABLE),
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

    // The database compares the name, so on MySQL and MariaDB the row can be of another spelling.
    /**
     * @return array{project: string, conversation: string, run_number: int|string}|null
     */
    private function rowUnderTheNameOf(HandOffNote $note): ?array
    {
        /** @var array{project: string, conversation: string, run_number: int|string}|false $row */
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT project, conversation, run_number FROM %s WHERE project = ? AND task = ?', HandOffNoteRecord::TABLE),
            [$note->project, $note->task],
        );

        return false === $row ? null : $row;
    }

    private function written(HandOffNote $note): bool
    {
        return $this->replaced($note) || (!$this->isHeldByALaterRun($note) && $this->added($note));
    }

    private function replaced(HandOffNote $note): bool
    {
        return 0 < $this->connection->executeStatement(
            sprintf('UPDATE %s SET note = ?, conversation = ?, run_number = ? WHERE project = ? AND task = ? AND run_number <= ?', HandOffNoteRecord::TABLE),
            [$note->text, $note->conversation->toRfc4122(), $note->runNumber, HandOffNoteRecord::projectKey($note->project), $note->task, $note->runNumber],
            [Types::JSON],
        );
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
                ['project' => HandOffNoteRecord::projectKey($note->project), 'task' => $note->task, 'note' => $note->text, 'conversation' => $note->conversation->toRfc4122(), 'run_number' => $note->runNumber, 'project_name' => $note->project],
                ['note' => Types::JSON],
            );

            return true;
        } catch (UniqueConstraintViolationException) {
            return $this->replaced($note);
        }
    }

    // Deleted, because after another rollback the release before would start a build from it; what it says about the other spellings' notes moves to their rows first, because it is what keeps an outdated one unread. Only the row that was read, because the release before may have written a newer one since.
    /**
     * @param array{project: string, conversation: string, run_number: int|string} $named
     */
    private function retire(array $named, HandOffNote $written): void
    {
        $this->connection->executeStatement(
            sprintf('UPDATE %s SET note = ? WHERE project_name = ? AND project <> ? AND task = ? AND run_number <= ? AND conversation <> ?', HandOffNoteRecord::TABLE),
            ['', $written->project, HandOffNoteRecord::projectKey($written->project), $written->task, $named['run_number'], $named['conversation']],
            [Types::JSON],
        );

        if ($named['project'] !== $written->project && !$this->isCopied($named, $written->task)) {
            $this->written(new HandOffNote($named['project'], $written->task, '', new UuidV7(), (int) $named['run_number']));
        }

        $this->connection->delete(HandOffNoteRecord::TABLE, ['project' => $written->project, 'task' => $written->task, 'conversation' => $named['conversation']]);
    }

    // Unchanged since the migration copied it, so its project's note is not outdated.
    /**
     * @param array{project: string, conversation: string, run_number: int|string} $named
     */
    private function isCopied(array $named, int $task): bool
    {
        return false !== $this->connection->fetchOne(
            sprintf('SELECT run_number FROM %s WHERE project = ? AND task = ? AND conversation = ?', HandOffNoteRecord::TABLE),
            [HandOffNoteRecord::projectKey($named['project']), $task, $named['conversation']],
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
