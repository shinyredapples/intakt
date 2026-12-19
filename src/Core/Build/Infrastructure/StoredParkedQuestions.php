<?php

declare(strict_types=1);

namespace Intakt\Core\Build\Infrastructure;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\ConversionException;
use Intakt\Core\Build\Contract\ParkedChoice;
use Intakt\Core\Build\Contract\ParkedQuestion;
use Intakt\Core\Build\Contract\ParkedQuestions;
use Intakt\Core\Build\Contract\ParkedTask;
use Intakt\Core\Build\Contract\PullRequestHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeIdEmpty;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\CommitIdMalformed;
use Symfony\Component\Uid\Uuid;
use ValueError;

// Read on the connection, as the parking writes the row, so the row is read as stored and never through an entity another holder changed.
final readonly class StoredParkedQuestions implements ParkedQuestions
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function of(string $project, int $task): ?ParkedQuestion
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT question, choices, recommendation, parked_at, run, change_id, head_hash FROM %s WHERE project = ? AND task = ?', ParkedTaskRecord::TABLE),
            [$project, $task],
            [ParameterType::STRING, ParameterType::INTEGER],
        );

        return false === $row ? null : $this->questionIn($row);
    }

    public function tasksOf(string $project): array
    {
        $tasks = $this->connection->fetchFirstColumn(
            sprintf('SELECT task FROM %s WHERE project = ? ORDER BY task', ParkedTaskRecord::TABLE),
            [$project],
            [ParameterType::STRING],
        );

        return array_map(static fn (mixed $task): ParkedTask => new ParkedTask(is_int($task) || is_string($task) ? (int) $task : 0), $tasks);
    }

    public function headsOf(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT question, choices, recommendation, parked_at, run, change_id, head_hash FROM %s WHERE project = ? ORDER BY task', ParkedTaskRecord::TABLE),
            [$project],
            [ParameterType::STRING],
        );

        $heads = [];

        foreach ($rows as $row) {
            $head = $this->questionIn($row)?->pullRequestHead;

            if ($head instanceof PullRequestHead) {
                $heads[] = $head;
            }
        }

        return $heads;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function questionIn(array $row): ?ParkedQuestion
    {
        $run = $row['run'] ?? null;

        // A row parked before rows named their run has none, so no reader can say which run it belongs to.
        if (!is_string($run) || !Uuid::isValid($run)) {
            return null;
        }

        try {
            $parkedAt = $this->connection->convertToPHPValue($row['parked_at'] ?? null, 'utc_datetime_immutable');
        } catch (ConversionException|ValueError) {
            // ValueError too, because PHP's date parser throws it for a text with a NUL character.
            return null;
        }

        $question = BuildQuestion::fromStored($this->decoded($row['question'] ?? null), $this->decoded($row['choices'] ?? null), $this->decoded($row['recommendation'] ?? null));
        $pullRequestHead = $this->pullRequestHeadIn($row);

        if (!$question instanceof BuildQuestion || !$parkedAt instanceof DateTimeImmutable || false === $pullRequestHead) {
            return null;
        }

        return new ParkedQuestion($question->question, $this->choicesOf($question), $question->recommendation, $parkedAt, $run, $pullRequestHead);
    }

    // Decoded to objects and not with the connection's json type, because an associative decoding turns {"0":"a"} into a list and so an object into choices.
    private function decoded(mixed $text): mixed
    {
        return is_string($text) ? json_decode($text, false, 8) : null;
    }

    // Null when neither column is set, as for a first build or a row parked before them; false for only one of them or a value no forge id takes, because such a row is outside the shape the parking writes.
    /**
     * @param array<string, mixed> $row
     */
    private function pullRequestHeadIn(array $row): PullRequestHead|false|null
    {
        $change = $row['change_id'] ?? null;
        $head = $row['head_hash'] ?? null;

        if (null === $change && null === $head) {
            return null;
        }

        if (!is_string($change) || !is_string($head)) {
            return false;
        }

        try {
            return new PullRequestHead(new ChangeId($change), new CommitId($head));
        } catch (ChangeIdEmpty|CommitIdMalformed) {
            return false;
        }
    }

    /**
     * @return non-empty-list<ParkedChoice>
     */
    private function choicesOf(BuildQuestion $question): array
    {
        return array_map(static fn (string $choice): ParkedChoice => new ParkedChoice($choice), $question->choices);
    }
}
