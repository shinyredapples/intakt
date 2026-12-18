<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\Contract\ReviewImageClis;
use Intakt\Core\Job\Contract\ReviewImageClisUnknown;

// Read from the manifest JobTools installs into every review image, so the check and the build cannot name different CLIs.
final readonly class ManifestReviewImageClis implements ReviewImageClis
{
    public function __construct(
        private string $manifest = CliManifest::PATH,
    ) {
    }

    public function includes(string $cli): bool
    {
        try {
            return in_array($cli, CliManifest::executablesFrom($this->manifest), true);
        } catch (JobImageNotBuilt $unusable) {
            throw ReviewImageClisUnknown::because($unusable);
        }
    }
}
