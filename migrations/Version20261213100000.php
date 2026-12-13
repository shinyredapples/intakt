<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Types\Types;
use Doctrine\Migrations\AbstractMigration;
use Intakt\Core\Dashboard\Infrastructure\LedgerBuildSteps;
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
        $table = $schema->createTable('ledger_current_build_step');
        $table->addColumn('task_key', Types::STRING, ['length' => 64]);
        $table->addColumn('position', Types::INTEGER, ['notnull' => false]);
        $table->addColumn('seen', Types::INTEGER);
        $table->setPrimaryKey(['task_key']);
    }

    // Here and not on a request: the table is filled from the steps stored so far, by the same rule that keeps it afterwards. A release before this one stores steps without the table, and the board reads every step stored after the newest one the table has seen, so a rollback and a new upgrade lose none.
    public function postUp(Schema $schema): void
    {
        $tasks = [];
        $rule = new LedgerBuildSteps();

        foreach ($this->connection->iterateAssociative('SELECT position, id, payload, recorded_at FROM ledger_event WHERE kind = ? ORDER BY position', [LedgerEventKind::BuildStepEnded->value]) as $row) {
            $id = $this->connection->convertToPHPValue($row['id'], 'uuid');
            $at = $this->connection->convertToPHPValue($row['recorded_at'], 'utc_datetime_immutable');
            $recorded = new RecordedEvent($id instanceof Uuid ? $id : Uuid::v7(), new LedgerEvent(LedgerEventKind::BuildStepEnded, (string) $row['payload']), $at);
            $payload = PayloadFields::of($recorded);
            $project = $payload->text('project') ?? '';
            $task = $payload->text('task') ?? '';

            if ('' !== $project && '' !== $task) {
                $tasks[CurrentBuildStep::keyOf($project, $task)][] = [$project, $task, (int) $row['position'], $recorded];
            }
        }

        foreach ($tasks as $key => $rows) {
            [$project, $task] = $rows[0];
            $byId = array_column(array_map(static fn (array $row): array => [$row[3]->id->toRfc4122(), $row[2]], $rows), 1, 0);
            $current = $rule->currentOf(new RecordedEvents(array_column($rows, 3)), $project, $task);
            $this->connection->insert('ledger_current_build_step', ['task_key' => $key, 'position' => null === $current ? null : $byId[$current->id->toRfc4122()], 'seen' => array_last($rows)[2]]);
        }
    }

    public function down(Schema $schema): void
    {
        $schema->dropTable('ledger_current_build_step');
    }
}
