<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Job\Contract\ContainerEngine;

// No path runs probes yet, so neither case claims a probe ran; the two only tell why, because an install without an engine never gets them (decision of 2026-11-13).
enum ProbeAvailability: string
{
    case Unavailable = 'unavailable';
    case NotYetBuilt = 'not_yet_built';

    // Read from whether the variable is left empty, not from isConfigured(), so a refused value still prints the review it failed instead of ending the command.
    public static function on(ContainerEngine $engine): self
    {
        return $engine->isLeftEmpty() ? self::Unavailable : self::NotYetBuilt;
    }

    public function reading(): string
    {
        return match ($this) {
            self::Unavailable => 'unavailable, no container engine is set, so the reviewers ran inside Intakt with the read-only review tools',
            self::NotYetBuilt => 'not available yet, a container engine is set but probes are not built yet',
        };
    }
}
