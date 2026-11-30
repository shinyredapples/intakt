<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

// Its own tree because the projects tree of the AI module refuses keys it does not know; each tree gets only its part of a project. The default is the one the Add project flow starts its slider at.
final readonly class WeeklyShareConfiguration implements ConfigurationInterface
{
    public const string KEY = 'weekly_share';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)
            ->arrayPrototype()->children()
            ->integerNode(self::KEY)->min(0)->max(100)->defaultValue(20);

        return $tree;
    }
}
