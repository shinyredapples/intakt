<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Domain;

use Doctrine\ORM\Mapping as ORM;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Symfony\Component\Uid\Uuid;

// The cancelled line whose status the forge took, one row per pull request, because only a taken write may end the retries; the head's ledger line cannot, since a release without the status may have written it.
#[ORM\Entity]
#[ORM\Table(name: 'watcher_cancelled_status')]
final class CancelledStatus
{
    #[ORM\Id]
    #[ORM\Column(name: 'change_ref', length: 255)]
    private readonly string $change;

    #[ORM\Column(length: 64)]
    private string $head;

    // The line, not only the head, because a later cancellation of the same head after a failed run is a new line that owes a status of its own.
    #[ORM\Column(name: 'cancelled_line', length: 36)]
    private string $line;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 255)]
        private readonly string $project,
        OpenChange $published,
        Uuid $line,
    ) {
        $this->change = $published->id->value;
        $this->head = $published->head->hash;
        $this->line = $line->toRfc4122();
    }

    // The whole key compared too, because the caller may hand in a row it did not look up for that pull request.
    public function answers(string $project, OpenChange $open, Uuid $line): bool
    {
        return $this->project === $project && $this->change === $open->id->value && $this->head === $open->head->hash && $this->line === $line->toRfc4122();
    }

    public function publishedOn(OpenChange $open, Uuid $line): void
    {
        $this->head = $open->head->hash;
        $this->line = $line->toRfc4122();
    }
}
