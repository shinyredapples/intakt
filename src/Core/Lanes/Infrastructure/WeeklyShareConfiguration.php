<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Its own tree because the projects tree of the AI module refuses keys it does not know; each tree gets only its part of a project.
final class WeeklyShareConfiguration implements ConfigurationInterface
{
    public const string KEY = 'share';

    // A project without a share competes with the whole week, so a single project, or several left unset, share the slots evenly.
    public const int DEFAULT_SHARE = 100;

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)
            ->arrayPrototype()->children()
            ->integerNode(self::KEY)->min(0)->max(100)->defaultValue(self::DEFAULT_SHARE);

        return $tree;
    }

    // Every share written is checked, but only a watched project's counts, because only a watched project has tasks a slot can take.
    /**
     * @param list<string>                           $watched
     * @param array<array-key, array<string, mixed>> $shares
     *
     * @return array<array-key, int>
     */
    public static function sharesOf(array $watched, array $shares): array
    {
        /** @var array<string, array{share: int}> $projects */
        $projects = new Processor()->processConfiguration(new self(), [['projects' => array_replace(array_fill_keys($watched, []), $shares)]])['projects'];

        return array_map(static fn (array $project): int => $project[self::KEY], array_intersect_key($projects, array_flip($watched)));
    }
}
