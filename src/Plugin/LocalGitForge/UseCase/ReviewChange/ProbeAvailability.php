<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

// Available and CanaryFailed report the canary at the head, because a reviewer in a review job runs its probes only behind a passed canary; Unavailable is an install without an engine, whose reviewers run in the app's own process without probes (#1650).
enum ProbeAvailability: string
{
    case Unavailable = 'unavailable';
    case Available = 'available';
    case CanaryFailed = 'canary_failed';

    public function reading(): string
    {
        return match ($this) {
            self::Unavailable => 'unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools',
            self::Available => 'available, the canary probe passed at the head, so reviewers in review jobs can run probes',
            self::CanaryFailed => 'unavailable, the canary probe failed at the head, so the probe path is broken and gives no findings',
        };
    }
}
