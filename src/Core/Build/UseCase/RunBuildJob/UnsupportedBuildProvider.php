<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Build\Contract\BuildProviders;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class UnsupportedBuildProvider extends RuntimeException implements ReportableFailure
{
    public function __construct(string $project, Tier $tier, Provider $provider)
    {
        parent::__construct(sprintf(
            'Project "%s" maps the "%s" tier to provider "%s", but a build job runs no CLI of it and needs provider %s.',
            $project,
            $tier->value,
            $provider->value,
            implode(' or ', array_map(static fn (Provider $runs): string => '"'.$runs->value.'"', BuildProviders::ALL)),
        ));
    }
}
