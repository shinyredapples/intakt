<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

// Everything the policy reads that the head changes, before and after, so an edit that keeps the dependency change keeps the digest, while a new source, artifact or setting at the same version or another one it replaces does not: docs/architecture/dependency-policy.md
final readonly class ComposerChangeDigest
{
    public function of(ComposerState $before, ComposerState $after): string
    {
        // Serialized, because it keeps the types apart and marks where each name ends.
        return hash('sha256', serialize([
            $this->changed($before->requirements, $after->requirements),
            $this->changed($before->manifestSettings, $after->manifestSettings),
            $this->changed($before->lockSettings, $after->lockSettings),
            $this->changed($before->stabilityFlags, $after->stabilityFlags),
            $this->changed(array_map($this->installed(...), $before->locked), array_map($this->installed(...), $after->locked)),
        ]));
    }

    // Each changed entry with what it replaces, because the same version is an update of an older one and a downgrade once main moved past it. An entry only main changed equals its base and drops out, so main moving elsewhere keeps the digest.
    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     *
     * @return array<array-key, array{list<mixed>, list<mixed>}>
     */
    private function changed(array $before, array $after): array
    {
        $changed = [];
        foreach (array_keys($before + $after) as $name) {
            [$replaced, $set] = [$this->valueOf($before, $name), $this->valueOf($after, $name)];

            if ($replaced !== $set) {
                $changed[$name] = [$replaced, $set];
            }
        }

        // By name, because the order of the entries in a file says nothing about the change.
        ksort($changed, SORT_STRING);

        return $changed;
    }

    // In a list, because an entry that is missing is not one that holds null.
    /**
     * @param array<array-key, mixed> $entries
     *
     * @return list<mixed>
     */
    private function valueOf(array $entries, int|string $name): array
    {
        return array_key_exists($name, $entries) ? [$entries[$name]] : [];
    }

    // Without the description of a release, because the policy judges only what Composer would download and run.
    /**
     * @return array{string, string, array<string, mixed>, array<string, mixed>}
     */
    private function installed(LockedPackage $package): array
    {
        return [$package->version, $package->group->value, $package->places, $package->effects];
    }
}
