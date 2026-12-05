<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\Domain;

use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

// Mapped so the migrations and the schema tool describe one table; its rows are written and read with DBAL, because a worker keeps its entity manager and a cached row would show an older result of the head.
#[ORM\Entity]
#[ORM\Table(name: 'handback_check_result')]
final readonly class CheckResultRecord
{
    /**
     * @param ?list<string> $passedGates
     */
    public function __construct(
        #[ORM\Id]
        #[ORM\Column(length: 64)]
        public string $head,
        #[ORM\Column(length: 32)]
        public string $verdict,
        #[ORM\Column]
        public int $durationMs,
        #[ORM\Column(type: Types::JSON, nullable: true)]
        public ?array $passedGates,
        #[ORM\Column(nullable: true)]
        public ?int $testCount,
    ) {
    }
}
