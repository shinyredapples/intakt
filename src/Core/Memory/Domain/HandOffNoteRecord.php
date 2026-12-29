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
        // The key projectKey() makes, or the name as written in a row of the release before, because that release finds its rows by the name.
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        public string $project,
        #[ORM\Id]
        #[ORM\Column]
        public int $task,
        // JSON, because a finding in the note may hold a NUL character, which PostgreSQL's text cannot store and a JSON escape can; the head in it beside the text and not in a column, because the release before would replace the text alone after a rollback and leave the older head.
        #[ORM\Column(type: Types::JSON)]
        public string $note,
        #[ORM\Column(length: 36)]
        public string $conversation,
        #[ORM\Column]
        public int $runNumber,
    ) {
    }

    // A digest, because the column inherits the engine's collation, and the MySQL and MariaDB default holds `App` and `app` for one name; prefixed, so the release before, which asks for a name, finds none of these rows after a rollback.
    public static function projectKey(string $project): string
    {
        return 'name-sha256/'.hash('sha256', $project);
    }
}
