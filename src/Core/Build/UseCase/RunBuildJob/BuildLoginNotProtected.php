<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\RunBuildJob;

use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

// Fixed words but for the provider, because the message is printed and stored and must repeat nothing of a login.
final class BuildLoginNotProtected extends RuntimeException implements ReportableFailure
{
    public static function for(Provider $provider): self
    {
        return new self(sprintf('No build job runs on "%s", because the login cannot be kept out of the job: the job\'s proxy needs a login of that provider it can sign the requests in with.', $provider->value));
    }
}
