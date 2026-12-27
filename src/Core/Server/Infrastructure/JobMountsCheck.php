<?php

declare(strict_types=1);

namespace Intakt\Core\Server\Infrastructure;

use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobMountProbe;
use Intakt\Core\Job\Contract\JobMountProbeResult;

// The doctor's view of the mount probe, because a job folder the engine cannot see at the same path should show here and not when a job fails on it (#4713).
final readonly class JobMountsCheck
{
    public const string NAME = 'job mounts';
    public const string SKIPPED = 'no container engine is configured (INTAKT_CONTAINER_ENGINE is empty), so jobs run in the app\'s own process and need no mounts';
    private const string REFUSED = 'cannot run (INTAKT_CONTAINER_ENGINE is neither empty nor docker)';
    private const string REFUSED_FIX = 'leave INTAKT_CONTAINER_ENGINE empty for an install without a container engine, or set it to docker';
    private const string IMAGE_FIX = 'no folder was checked; make sure the container engine runs and can download from the package mirrors, then run this check again';
    private const string MOUNT_FIX = 'the container engine must see %s at the same path: mount that folder into the Intakt container from the same path on the engine\'s host, as "Running Intakt in Docker with job containers" in the user manual shows';

    public function __construct(
        private ContainerEngine $engine,
        private JobMountProbe $probe,
    ) {
    }

    /**
     * @return array<string, DoctorCheckVerdict>|null
     */
    public function run(): ?array
    {
        // Null and not an empty list, because an install without an engine skips the check rather than passing it.
        if ($this->engine->isLeftEmpty()) {
            return null;
        }

        if ($this->engine->isRefused()) {
            return [self::NAME => DoctorCheckVerdict::failed(self::REFUSED, self::REFUSED_FIX)];
        }

        try {
            $results = $this->probe->probeEveryFolder();
        } catch (DockerEngineFailed $failure) {
            return [self::NAME => DoctorCheckVerdict::failed($failure->getMessage(), self::IMAGE_FIX)];
        }

        $verdicts = [];
        foreach ($results as $result) {
            $verdicts['job mount '.$result->folder] = $this->verdictOf($result);
        }

        return $verdicts;
    }

    private function verdictOf(JobMountProbeResult $result): DoctorCheckVerdict
    {
        return null === $result->failure
            ? DoctorCheckVerdict::passed()
            : DoctorCheckVerdict::failed($result->failure, sprintf(self::MOUNT_FIX, $result->folder));
    }
}
