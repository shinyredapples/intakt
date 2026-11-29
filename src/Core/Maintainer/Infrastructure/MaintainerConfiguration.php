<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

// Its own tree because the projects tree refuses keys it does not know; the threshold is the owner's for the one installation.
final class MaintainerConfiguration implements ConfigurationInterface
{
    // A third, because the design names more than a third urgent as the default: docs/design/05-architecture/09-maintainer-agent.md
    public const float DEFAULT_URGENT_SHARE = 1 / 3;

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->addDefaultsIfNotSet()->children()->arrayNode('maintainer')->addDefaultsIfNotSet()->children()
            ->floatNode('urgent_share')
                // A whole number such as 1 stays an integer otherwise, and the parameter is typed float.
                ->beforeNormalization()->ifTrue(is_int(...))->then(static fn (int $share): float => (float) $share)->end()
                ->defaultValue(self::DEFAULT_URGENT_SHARE)
                ->min(0.0)
                ->max(1.0);

        return $tree;
    }
}
