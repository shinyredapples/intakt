<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Its own tree because the projects tree of the AI module refuses keys it does not know.
final class WeeklyShareConfiguration implements ConfigurationInterface
{
    public const string KEY = 'weekly_share';

    // The default weight, the largest there is, so a project the owner set no share for never weighs less than one that has a share; its recorded starts can still put it behind another project.
    private const int DEFAULT_SHARE = 100;

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)
            ->arrayPrototype()->children()
            ->variableNode(self::KEY)->defaultValue(self::DEFAULT_SHARE)
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !is_int($value) || $value < 0 || $value > 100)
                ->thenInvalid('The weekly share of this project (weekly_share) must be a whole number from 0 to 100, for example 40; 0 starts no build for it.');

        return $tree;
    }

    // Each share is validated alone under a fixed key, so no project name (a lone project named 0 reads as a list) can change how the tree reads the others.
    /**
     * @param list<int|string>         $projectKeys
     * @param array<int|string, mixed> $written
     *
     * @return array<int|string, int>
     */
    public static function sharesOf(array $projectKeys, array $written): array
    {
        $shares = [];
        foreach ($projectKeys as $key) {
            $section = array_key_exists($key, $written) ? [self::KEY => $written[$key]] : [];
            /** @var array{projects: array<string, array{weekly_share: int}>} $processed */
            $processed = new Processor()->processConfiguration(new self(), [['projects' => ['project' => $section]]]);
            $shares[$key] = $processed['projects']['project'][self::KEY];
        }

        return $shares;
    }
}
