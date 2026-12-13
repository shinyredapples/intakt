<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use DateTimeImmutable;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\Name\UnqualifiedName;
use Doctrine\DBAL\Schema\PrimaryKeyConstraint;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\Table;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
use Intakt\Core\Dashboard\Infrastructure\LedgerCurrentBuildStep;
use Intakt\Core\Ledger\Contract\LedgerEvent;
use Intakt\Core\Ledger\Contract\LedgerEventKind;
use Intakt\Core\Ledger\Contract\PayloadFields;
use Intakt\Core\Ledger\Contract\RecordedEvent;
use Intakt\Core\Ledger\Contract\RecordedEvents;
use Intakt\Core\Ledger\Domain\CurrentBuildStep;
use Symfony\Component\Uid\Uuid;

final class Version20261213100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Keep beside the ledger the build step that shows each task, so the board does not read the steps behind it';
    }

    public function up(Schema $schema): void
    {
        foreach ($this->platform->getCreateTableSQL($this->currentBuildStep()) as $sql) {
            $this->addSql($sql);
        }
    }

    // Here and not on a request: the table is filled from the steps stored so far, by the same rule that keeps it afterwards. A release before this one stores steps without the table, and the board reads every step stored after the newest one the table has seen, so a rollback and a new upgrade lose none.
    public function postUp(Schema $schema): void
    {
        $rule = new LedgerCurrentBuildStep(new LedgerBuildSteps());

        foreach ($this->storedStepsByTask() as $key => $rows) {
            $events = new RecordedEvents(array_column($rows, 'event'));
            $current = $rule->currentOf($events, $rows[0]['project'], $rows[0]['task']);
            $positions = array_column(array_map(static fn (array $row): array => [$row['event']->id->toRfc4122(), $row['position']], $rows), 1, 0);
            $this->connection->insert('ledger_current_build_step', [
                'task_key' => $key,
                'position' => $current instanceof RecordedEvent ? $positions[$current->id->toRfc4122()] : null,
                'seen' => array_last(array_column($rows, 'position')) ?? 0,
            ]);
        }
    }

    public function down(Schema $schema): void
    {
        $this->addSql($this->platform->getDropTableSQL('ledger_current_build_step'));
    }

    private function currentBuildStep(): Table
    {
        return Table::editor()
            ->setUnquotedName('ledger_current_build_step')
            ->setColumns(
                Column::editor()->setUnquotedName('task_key')->setTypeName(Types::STRING)->setLength(64)->create(),
                Column::editor()->setUnquotedName('position')->setTypeName(Types::INTEGER)->setNotNull(false)->create(),
                Column::editor()->setUnquotedName('seen')->setTypeName(Types::INTEGER)->create(),
            )
            ->setPrimaryKeyConstraint(PrimaryKeyConstraint::editor()->setColumnNames(UnqualifiedName::unquoted('task_key'))->create())
            ->create();
    }

    /**
     * @return array<string, list<array{event: RecordedEvent, position: int, project: string, task: string}>>
     */
    private function storedStepsByTask(): array
    {
        $tasks = [];

        foreach ($this->connection->iterateAssociative('SELECT position, id, payload, recorded_at FROM ledger_event WHERE kind = ? ORDER BY position', [LedgerEventKind::BuildStepEnded->value]) as $row) {
            $id = $this->connection->convertToPHPValue($row['id'], 'uuid');
            $at = $this->connection->convertToPHPValue($row['recorded_at'], 'utc_datetime_immutable');

            if (!$id instanceof Uuid || !$at instanceof DateTimeImmutable || !is_string($row['payload']) || !is_numeric($row['position'])) {
                continue;
            }

            $event = new RecordedEvent($id, new LedgerEvent(LedgerEventKind::BuildStepEnded, $row['payload']), $at);
            $fields = PayloadFields::of($event);
            $project = $fields->text('project') ?? '';
            $task = $fields->text('task') ?? '';

            if ('' !== $project && '' !== $task) {
                $tasks[CurrentBuildStep::keyOf($project, $task)][] = ['event' => $event, 'position' => (int) $row['position'], 'project' => $project, 'task' => $task];
            }
        }

        return $tasks;
    }
}
