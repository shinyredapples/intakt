<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Domain;

use Intakt\Core\Git\Contract\Paths;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// The floor paths that are as they were in the commit the owner answered, kept with that commit because the request names it.
#[Exclude]
final readonly class UnchangedFloors
{
    // No control, format, line or paragraph character, because such a path can read as another line or another path.
    private const string ONE_LINE = '/\A[^\p{C}\p{Zl}\p{Zp}]+\z/u';

    public function __construct(
        public string $answered,
        public Paths $paths,
    ) {
    }

    // A path that cannot stand on its own line is left out, because the list only informs. A path that is no UTF-8 matches nothing, so it is left out too.
    public function lines(): string
    {
        return implode("\n", array_filter([...$this->paths], static fn (string $path): bool => 1 === preg_match(self::ONE_LINE, $path)));
    }
}
