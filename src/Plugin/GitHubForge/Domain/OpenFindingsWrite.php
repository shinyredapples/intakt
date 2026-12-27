<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Doctrine\ORM\Mapping as ORM;

// In the database and not a cache pool, because a deploy empties the pools and every standing split approval would then be withdrawn at its next check. Written on the connection, so the row stays out of the entity manager.
#[ORM\Entity]
#[ORM\Table(name: self::TABLE)]
final readonly class OpenFindingsWrite
{
    public const string TABLE = 'github_open_findings_write';

    public function __construct(
        // The publication's review token, at most 128 characters (ReviewToken).
        #[ORM\Id]
        #[ORM\Column(length: 128)]
        private string $token,
        #[ORM\Column(name: 'description_before', type: 'text')]
        private string $before,
        // A digest, because the written description is only ever compared.
        #[ORM\Column(name: 'written_digest', length: 64)]
        private string $written,
    ) {
    }

    public static function of(string $token, string $before, string $written): self
    {
        return new self($token, $before, self::digestOf($written));
    }

    public static function digestOf(string $written): string
    {
        return hash('sha256', $written);
    }

    /**
     * @return array{token: string}
     */
    public function key(): array
    {
        return ['token' => $this->token];
    }

    /**
     * @return array{description_before: string, written_digest: string}
     */
    public function values(): array
    {
        return ['description_before' => $this->before, 'written_digest' => $this->written];
    }
}
