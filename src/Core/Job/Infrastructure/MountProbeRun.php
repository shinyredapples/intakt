<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\JobId;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// New names and a new token for every run, so two probes at once never read each other's marker or meet each other's container.
#[Exclude]
final readonly class MountProbeRun
{
    public const string NAME = 'intakt-mount-probe';

    private function __construct(
        public string $folder,
        private string $run,
        public string $token,
    ) {
    }

    public static function in(string $folder): self
    {
        return new self($folder, bin2hex(random_bytes(8)), bin2hex(random_bytes(16)));
    }

    public function marker(): string
    {
        return sprintf('%s/.%s-%s', $this->folder, self::NAME, $this->run);
    }

    public function containerName(): string
    {
        return self::NAME.'-'.$this->run;
    }

    // A job id for the label and the lock, so a sweep removes a probe container a crash left behind and leaves a running one alone.
    public function job(): JobId
    {
        return new JobId('mount-probe-'.$this->run);
    }
}
