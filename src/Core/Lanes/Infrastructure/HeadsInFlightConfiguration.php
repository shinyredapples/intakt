<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Its own tree because the projects tree of the AI module refuses keys it does not know.
final class HeadsInFlightConfiguration implements ConfigurationInterface
{
    public const string KEY = 'heads_in_flight';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)
            ->arrayPrototype()->children()
            ->variableNode(self::KEY)->defaultNull()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !is_int($value) || $value < 0)
                ->thenInvalid('The limit on open pull requests of this project (heads_in_flight) must be a whole number of 0 or more, for example 4; 0 turns the limit off, and leaving it out sets it to the build slots.');

        return $tree;
    }

    // Each limit is validated alone under a fixed key, so no project name (a lone project named 0 reads as a list) can change how the tree reads the others. Null where the project sets none, because the default is the build slots, a parameter this file is read before.
    /**
     * @param list<int|string>         $projectKeys
     * @param array<int|string, mixed> $written
     *
     * @return array<int|string, ?int>
     */
    public static function limitsOf(array $projectKeys, array $written): array
    {
        $limits = [];
        foreach ($projectKeys as $key) {
            $section = array_key_exists($key, $written) ? [self::KEY => $written[$key]] : [];
            /** @var array{projects: array<string, array{heads_in_flight: ?int}>} $processed */
            $processed = new Processor()->processConfiguration(new self(), [['projects' => ['project' => $section]]]);
            $limits[$key] = $processed['projects']['project'][self::KEY];
        }

        return $limits;
    }
}
