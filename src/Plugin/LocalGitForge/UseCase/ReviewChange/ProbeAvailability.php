<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

// Available and CanaryFailed report the head's canary, because local reviewers have no probe tool (#4555); Unavailable means no engine.
enum ProbeAvailability: string
{
    case Unavailable = 'unavailable';
    case Available = 'available';
    case CanaryFailed = 'canary_failed';

    public function reading(): string
    {
        return match ($this) {
            self::Unavailable => 'unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools',
            self::Available => 'available, the canary probe passed at the head, though reviewers of a local round run no probes',
            self::CanaryFailed => 'unavailable, the canary probe failed at the head, so the probe path is broken and gives no findings',
        };
    }
}
