<?php

declare(strict_types=1);

namespace Intakt\Plugin\PhpLanguage\Domain;

// Everything the policy reads that the head changes, as the head has it, so an edit that keeps the dependency change keeps the digest and a new source, artifact or setting at the same version does not: docs/architecture/dependency-policy.md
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

    // Each changed entry as the head has it (none when the head removed it), and not what the base had, so main moving under the change alone keeps the digest.
    /**
     * @param array<array-key, mixed> $before
     * @param array<array-key, mixed> $after
     *
     * @return array<array-key, list<mixed>>
     */
    private function changed(array $before, array $after): array
    {
        $changed = [];
        foreach (array_keys($before + $after) as $name) {
            if (array_key_exists($name, $before) !== array_key_exists($name, $after) || ($before[$name] ?? null) !== ($after[$name] ?? null)) {
                $changed[$name] = array_key_exists($name, $after) ? [$after[$name]] : [];
            }
        }

        // By name, because the order of the entries in a file says nothing about the change.
        ksort($changed, SORT_STRING);

        return $changed;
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
