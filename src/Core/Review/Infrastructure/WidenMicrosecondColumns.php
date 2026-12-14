<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\ColumnEditor;
use Doctrine\ORM\Tools\Event\GenerateSchemaTableEventArgs;
use Doctrine\ORM\Tools\ToolEvents;

// A schema the tool builds from the mapping (the tests' schema) gets the fractional digits migration Version20261214100000 gives the stored columns, so the microseconds survive there too.
#[AsDoctrineListener(event: ToolEvents::postGenerateSchemaTable)]
final readonly class WidenMicrosecondColumns
{
    public function __construct(private Connection $connection)
    {
    }

    public function postGenerateSchemaTable(GenerateSchemaTableEventArgs $args): void
    {
        $table = $args->getClassTable();
        $widened = array_filter($table->getColumns(), static fn ($column): bool => MicrosecondDateTimeImmutableType::NAME === $column->getTypeName());
        $platform = $this->connection->getDatabasePlatform();
        $declaration = new MicrosecondDateTimeImmutableType()->fractionalDeclaration($platform);

        if ([] === $widened || null === $declaration) {
            return;
        }

        $editor = $table->edit();
        foreach ($widened as $column) {
            $editor->modifyColumn($column->getObjectName(), static function (ColumnEditor $column) use ($declaration): void {
                $column->setColumnDefinition($declaration);
            });
        }

        $args->setClassTable($editor->create());
    }
}
