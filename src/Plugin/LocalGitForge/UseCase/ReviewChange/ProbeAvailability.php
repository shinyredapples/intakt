<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

// No reviewer has a probe tool yet (#4555), so no case claims a probe of a reviewer ran: Available and CanaryFailed report the canary at the head, Unavailable an install without an engine, which never gets probes (decision of 2026-11-13).
enum ProbeAvailability: string
{
    case Unavailable = 'unavailable';
    case Available = 'available';
    case CanaryFailed = 'canary_failed';

    public function reading(): string
    {
        return match ($this) {
            self::Unavailable => 'unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools',
            self::Available => 'available, the canary probe passed at the head, though no reviewer runs probes yet',
            self::CanaryFailed => 'unavailable, the canary probe failed at the head, so the probe path is broken and gives no findings',
        };
    }
}
