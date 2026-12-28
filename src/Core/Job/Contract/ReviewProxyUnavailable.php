<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Contract;

use Intakt\Core\Platform\Contract\ReportableFailure;
use RuntimeException;

final class ReviewProxyUnavailable extends RuntimeException implements ReportableFailure
{
    // The command is null when building the image would not help, because the engine or the release's sources cannot be read.
    private function __construct(
        public readonly string $detail,
        public readonly ?string $command,
    ) {
        parent::__construct('The review was not started. '.$detail);
    }

    public static function imageMissing(string $image): self
    {
        $command = self::buildCommandOf($image);

        return new self(sprintf('The Docker Engine does not have this release\'s egress proxy image. Intakt builds it once a review asks to start, and reviews start when it is there. If this stays, the log says why the build failed; to build it by hand on the engine\'s host, run "%s" in a checkout of this release.', $command), $command);
    }

    public static function unknown(DockerEngineFailed $failure): self
    {
        return new self('Intakt cannot tell whether the Docker Engine has this release\'s egress proxy image, and reviews start once it can. The reason: '.$failure->getMessage(), null);
    }

    public static function buildCommandOf(string $image): string
    {
        return sprintf('docker build -t %s docker/egress-proxy', $image);
    }
}
