<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Infrastructure;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Types\Types;
use Intakt\Core\Memory\Contract\HandOffNote;
use Intakt\Core\Memory\Contract\HandOffNotes;
use Intakt\Core\Memory\Domain\HandOffNoteRecord;
use Intakt\Core\Platform\Contract\RefusedCommit;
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
        $outer = $this->connection->getTransactionNestingLevel();

        try {
            $this->connection->transactional(function () use ($note): void {
                $this->drop($note->project, $note->task);
                $this->connection->insert(
                    HandOffNoteRecord::TABLE,
                    ['project' => $note->project, 'task' => $note->task, 'note' => $note->text, 'conversation' => $note->conversation->toRfc4122()],
                    ['task' => Types::INTEGER, 'note' => Types::JSON],
                );
            });
        } catch (Exception $refused) {
            RefusedCommit::rollBackWhatItLeftOpen($this->connection, $outer);

            throw $refused;
        }
    }

    #[Override]
    public function of(string $project, int $task): ?HandOffNote
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT note, conversation FROM %s WHERE project = ? AND task = ?', HandOffNoteRecord::TABLE),
            [$project, $task],
            [Types::STRING, Types::INTEGER],
        );

        return false === $row ? null : $this->noteIn($project, $task, $row);
    }

    #[Override]
    public function drop(string $project, int $task): void
    {
        $this->connection->delete(HandOffNoteRecord::TABLE, ['project' => $project, 'task' => $task], ['task' => Types::INTEGER]);
    }

    // None for a row of another shape, because a build can start without a note but not from one nobody can read.
    /**
     * @param array<string, mixed> $row
     */
    private function noteIn(string $project, int $task, array $row): ?HandOffNote
    {
        $text = is_string($row['note'] ?? null) ? json_decode($row['note']) : null;
        $conversation = $row['conversation'] ?? null;

        return is_string($text) && is_string($conversation) && UuidV7::isValid($conversation) ? new HandOffNote($project, $task, $text, new UuidV7($conversation)) : null;
    }
}
