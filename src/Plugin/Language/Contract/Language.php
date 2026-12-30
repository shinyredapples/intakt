<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

use NoDiscard;

interface Language
{
    // The manifest and lock files the dependency policy reads, from the repository's root, so the caller reads them at each revision it compares.
    /**
     * @return non-empty-list<DependencyPath>
     */
    public function dependencyFiles(): array;

    // One decision about the head's files against those of every merge base, asked together so that the lookups it needs share one limit. The bases are read one by one, and none after the first comparison that could not be made.
    /**
     * @param iterable<DependencyFiles> $bases
     */
    #[NoDiscard]
    public function decideDependencies(iterable $bases, DependencyFiles $new): DependencyDecision;
}
