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
use Intakt\Core\Build\Contract\QuestionedHead;
use Intakt\Core\Build\Domain\BuildQuestion;
use Intakt\Core\Build\Domain\ParkedTaskRecord;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Review\Contract\ChangeAddress;
use Symfony\Component\Uid\Uuid;
use ValueError;

// Read on the connection, as the parking writes the row, so the row is read as stored and never through an entity another holder changed.
final readonly class StoredParkedQuestions implements ParkedQuestions
{
    public function __construct(
        private Connection $connection,
        private Ledger $ledger,
    ) {
    }

    public function of(string $project, int $task): ?ParkedQuestion
    {
        $row = $this->connection->fetchAssociative(
            sprintf('SELECT question, choices, recommendation, parked_at, run FROM %s WHERE project = ? AND task = ?', ParkedTaskRecord::TABLE),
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

    // The rows first, so a project without a stored question costs no read of the ledger; then the parking lines of exactly the stored rows' runs, because a parking line of a run whose question was answered or replaced holds up nothing.
    public function headsHeldUpOn(string $project, string $change): array
    {
        $runs = $this->openRunsOf($project);

        if ([] === $runs) {
            return [];
        }

        $heads = [];

        foreach ($this->ledger->readOfKindsMentioning(new Mentions(...array_keys($runs)), LedgerEventKind::TaskParked) as $line) {
            $payload = PayloadFields::of($line);
            $run = $payload->text('run') ?? '';
            $parkedOn = $payload->text('change');
            $head = $payload->text('head');

            if (isset($runs[$run]) && $project === $payload->text('project') && (string) $runs[$run] === $payload->text('task') && null !== $parkedOn && null !== $head && ChangeAddress::sameChange($parkedOn, $change)) {
                $heads[$head] = new QuestionedHead($head);
            }
        }

        return array_values($heads);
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

        if (!$question instanceof BuildQuestion || !$parkedAt instanceof DateTimeImmutable) {
            return null;
        }

        return new ParkedQuestion($question->question, $this->choicesOf($question), $question->recommendation, $parkedAt, $run);
    }

    // Decoded to objects and not with the connection's json type, because an associative decoding turns {"0":"a"} into a list and so an object into choices.
    private function decoded(mixed $text): mixed
    {
        return is_string($text) ? json_decode($text, false, 8) : null;
    }

    /**
     * @return non-empty-list<ParkedChoice>
     */
    private function choicesOf(BuildQuestion $question): array
    {
        return array_map(static fn (string $choice): ParkedChoice => new ParkedChoice($choice), $question->choices);
    }

    // Only rows of() would give, because a question no reader can vouch for must not hold up a head either; keyed by run, because the parking lines name the run.
    /**
     * @return array<string, int>
     */
    private function openRunsOf(string $project): array
    {
        $rows = $this->connection->fetchAllAssociative(
            sprintf('SELECT task, question, choices, recommendation, parked_at, run FROM %s WHERE project = ?', ParkedTaskRecord::TABLE),
            [$project],
            [ParameterType::STRING],
        );
        $runs = [];

        foreach ($rows as $row) {
            $question = $this->questionIn($row);
            $task = $row['task'] ?? null;

            if ($question instanceof ParkedQuestion && (is_int($task) || is_string($task))) {
                $runs[$question->run] = (int) $task;
            }
        }

        return $runs;
    }
}
