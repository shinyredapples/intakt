<?php

declare(strict_types=1);

namespace Intakt\Core\HandBack\UseCase\RunCheckJob;

use Intakt\Core\Job\Contract\JobInput;

// One commit to check, whether a bundle brought it or it is main's own head, so both checks run the same job; the source is the pair of arguments after the mirror in docker/job/check.sh.
final readonly class CheckedHead
{
    /**
     * @param array{string, string} $source
     * @param list<JobInput>        $inputs
     */
    public function __construct(
        public string $repository,
        public string $commit,
        public string $image,
        public ?string $configuredCommand,
        public array $source,
        public array $inputs = [],
    ) {
    }
}
