<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\JobImages;

final readonly class EngineJobImages implements JobImages
{
    public function __construct(
        private DockerEngine $engine,
    ) {
    }

    public function idOf(string $image): string
    {
        return $this->engine->imageId($image);
    }
}
