<?php

declare(strict_types=1);

namespace Intakt\Plugin\Language\Contract;

use NoDiscard;

interface Language
{
    #[NoDiscard]
    public function decideDependencies(DependencyFiles $old, DependencyFiles $new): DependencyDecision;
}
