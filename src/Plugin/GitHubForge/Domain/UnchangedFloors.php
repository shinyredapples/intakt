<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Core\Git\Contract\Paths;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The floor paths that are as they were in the commit the owner answered, kept with that commit because the request names it.
#[Exclude]
final readonly class UnchangedFloors
{
    // Visible ASCII with single spaces inside, because a hidden character, an edge space or a look-alike letter makes a path read as another file.
    private const string READS_AS_ITSELF = '/\A[!-~]++(?: [!-~]++)*+\z/';

    public function __construct(
        public string $answered,
        public Paths $paths,
    ) {
    }

    // Any other path is left out, because the list only informs and the owner must not take a changed file for an unchanged one.
    public function lines(): string
    {
        return implode("\n", array_filter([...$this->paths], static fn (string $path): bool => 1 === preg_match(self::READS_AS_ITSELF, $path)));
    }
}
