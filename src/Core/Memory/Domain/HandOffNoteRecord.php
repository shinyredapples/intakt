<?php

declare(strict_types=1);

namespace Intakt\Core\Memory\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Mapped so the migrations and the schema tool describe one table; its rows are written and read with DBAL, because a worker keeps its entity manager and a cached row would show an older note.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class HandOffNoteRecord
{
    public const string TABLE = 'memory_hand_off_note';

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column]
        public int $task,
        // Part of the key, because the name's column inherits the engine's collation, and the MySQL and MariaDB default holds `App` and `app` for one name; empty in a row the release before wrote.
        #[ORM\Id]
        #[ORM\Column(length: 64, options: ['default' => ''])]
        public string $projectKey,
        // JSON, because a finding in the note may hold a NUL character, which PostgreSQL's text cannot store and a JSON escape can.
        #[ORM\Column(type: Types::JSON)]
        public string $note,
        #[ORM\Column(length: 36)]
        public string $conversation,
        #[ORM\Column]
        public int $runNumber,
    ) {
    }

    public static function projectKey(string $project): string
    {
        return hash('sha256', $project);
    }
}
