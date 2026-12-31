<?php

declare(strict_types=1);

namespace Intakt\Core\Git\Infrastructure;

use Intakt\Core\Git\Contract\ApprovalFloor;
use Intakt\Core\Git\Domain\ProtectedPaths;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\TreeBuilder;
use Symfony\Component\Config\Definition\ConfigurationInterface;

// Its own tree because the projects tree of the AI module refuses keys it does not know; each tree gets only its part of a project.
final class ProtectedPathsConfiguration implements ConfigurationInterface
{
    public function getConfigTreeBuilder(): TreeBuilder
    {
        $tree = new TreeBuilder('intakt');
        $project = $tree->getRootNode()->children()->arrayNode('projects')->useAttributeAsKey('name')->normalizeKeys(false)->arrayPrototype();
        $project->children()
            ->arrayNode('protected_paths')->stringPrototype()->end()->end()
            ->append($this->floors());
        // A floor path is protected also without its own entry in the list, so no floor can be left out of what protects it. Checked here with the rule the check itself applies, so a malformed entry fails at boot instead of protecting nothing.
        $project->validate()->always(static function (array $project): array {
            /** @var array{protected_paths: list<string>, approval_floors: array<string, list<string>>} $project */
            $entries = array_values(array_unique(array_merge($project['protected_paths'], ...array_values($project['approval_floors']))));
            new ProtectedPaths($entries);

            return [...$project, 'protected_paths' => $entries];
        })->end();

        return $tree;
    }

    private function floors(): ArrayNodeDefinition
    {
        $floors = new ArrayNodeDefinition('approval_floors');
        $floors->addDefaultsIfNotSet();
        foreach (ApprovalFloor::cases() as $floor) {
            $floors->children()->arrayNode($floor->value)->stringPrototype();
        }

        return $floors;
    }
}
