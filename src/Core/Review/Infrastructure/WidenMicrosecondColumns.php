<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Schema\Column;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\DBAL\Schema\TableEditor;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

// A schema the tool builds from the mapping (the tests' schema) gets the fractional digits migration Version20261214100000 gives the stored columns, so the microseconds survive there too.
#[AsDoctrineListener(event: ToolEvents::postGenerateSchema)]
final readonly class WidenMicrosecondColumns
{
    // The platform of the manager that builds the schema, not of the default connection, because a test may build a SQLite schema with the default manager's listeners while the default connection is a server.
    public function postGenerateSchema(GenerateSchemaEventArgs $args): void
    {
        $declaration = new MicrosecondDateTimeImmutableType()->fractionalDeclaration($args->getEntityManager()->getConnection()->getDatabasePlatform());

        if (null === $declaration) {
            return;
        }

        $schema = $args->getSchema();
        $editor = $schema->edit();
        foreach ($schema->getTables() as $table) {
            $widened = array_filter($table->getColumns(), static fn (Column $column): bool => MicrosecondDateTimeImmutableType::NAME === $column->getTypeName());

            if ([] === $widened) {
                continue;
            }

            $editor->modifyTable($table->getObjectName(), static function (TableEditor $table) use ($widened, $declaration): void {
                foreach ($widened as $column) {
                    $table->modifyColumn($column->getObjectName(), static function (ColumnEditor $column) use ($declaration): void {
                        $column->setColumnDefinition($declaration);
                    });
                }
            });
        }

        $args->setSchema($editor->create());
    }
}
