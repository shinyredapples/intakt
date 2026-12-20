<?php

declare(strict_types=1);

namespace Intakt\Core\Lanes\Infrastructure;

use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;
use Symfony\Component\Config\Definition\Processor;

// Its own tree because the projects tree of the AI module refuses keys it does not know. Off where another controller already reruns the project's CI, because two one-rerun policies on the same pull request ask the forge twice.
final class TransientCiRerunConfiguration implements ConfigurationInterface
{
    public const string KEY = 'rerun_transient_ci';

    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)
            ->arrayPrototype()->children()
            ->variableNode(self::KEY)->defaultTrue()
            ->validate()
                ->ifTrue(static fn (mixed $value): bool => !is_bool($value))
                ->thenInvalid('Whether Intakt reruns a transiently failed CI of this project once (rerun_transient_ci) must be true or false; false leaves reruns to another controller, and leaving it out turns it on.');

        return $tree;
    }

    // Each setting is validated alone under a fixed key, so no project name (a lone project named 0 reads as a list) can change how the tree reads the others.
    /**
     * @param list<int|string>         $projectKeys
     * @param array<int|string, mixed> $written
     *
     * @return array<int|string, bool>
     */
    public static function ownersOf(array $projectKeys, array $written): array
    {
        $owners = [];
        foreach ($projectKeys as $key) {
            $section = array_key_exists($key, $written) ? [self::KEY => $written[$key]] : [];
            /** @var array{projects: array<string, array{rerun_transient_ci: bool}>} $processed */
            $processed = new Processor()->processConfiguration(new self(), [['projects' => ['project' => $section]]]);
            $owners[$key] = $processed['projects']['project'][self::KEY];
        }

        return $owners;
    }
}
