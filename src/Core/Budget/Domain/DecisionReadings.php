<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\Domain;

use Intakt\Core\Budget\Contract\WindowUse;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Read once per decision, so the start decision and the release search judge every later instant on the same readings and overrides of the account and of its pool.
#[Exclude]
final readonly class DecisionReadings
{
    /**
     * @param array<string, WindowUse>                                       $uses
     * @param list<array{use: WindowUse, overrides: ActiveCeilingOverrides}> $peers
     */
    public function __construct(
        public array $uses,
        public ActiveCeilingOverrides $overrides,
        public array $peers,
    ) {
    }

    /**
     * @param array<string, WindowUse> $uses
     */
    public function withUses(array $uses): self
    {
        return new self($uses, $this->overrides, $this->peers);
    }
}
