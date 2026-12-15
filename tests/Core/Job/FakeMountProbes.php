<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Symfony\Component\HttpClient\Response\MockResponse;

// Kept apart from FakeDockerEngine, because a mount probe needs the engine's host played: a bind source it lacks, a folder that holds other files there, and a probe that never ends.
final class FakeMountProbes
{
    /** @var list<string> */
    private array $refused = [];

    /** @var list<string> */
    private array $hidden = [];

    private bool $hanging = false;

    /** @var array<string, Closure(string): array{int, bool}> */
    private array $behaviors = [];

    /** @var list<string> */
    private array $hangingJobs = [];

    /** @var Closure(string): void */
    private Closure $onStart;

    public function __construct()
    {
        $this->onStart = static function (string $job): void {
        };
    }

    public function refuse(string $source): void
    {
        $this->refused[] = $source;
    }

    public function hide(string $source): void
    {
        $this->hidden[] = $source;
    }

    public function hang(): void
    {
        $this->hanging = true;
    }

    /**
     * @param Closure(string): void $hook
     */
    // Called with the probe's job id while its container runs, so a test can look at what holds meanwhile.
    public function whenStarted(Closure $hook): void
    {
        $this->onStart = $hook;
    }

    /**
     * @param array<string, mixed> $options
     */
    // Null lets the engine create the container, so every create passes here first and a probe's way to play its run is recorded on the way.
    public function refusalOf(array $options): ?MockResponse
    {
        /** @var array{Labels?: array<string, string>, Entrypoint?: list<string>, HostConfig?: array{Mounts?: list<array{Source: string, Target: string}>}} $definition */
        $definition = json_decode(is_string($options['body'] ?? null) ? $options['body'] : '{}', true, flags: JSON_THROW_ON_ERROR);
        $mounts = $definition['HostConfig']['Mounts'] ?? [];
        $refused = array_values(array_intersect(array_column($mounts, 'Source'), $this->refused));

        if ([] !== $refused) {
            // Worded as the engine words it, so a test sees the message an owner would.
            return new MockResponse(json_encode(['message' => 'invalid mount config for type "bind": bind source path does not exist: '.$refused[0]], JSON_THROW_ON_ERROR), ['http_code' => 400]);
        }

        $this->record($definition['Labels']['intakt.job'] ?? '', $definition['Entrypoint'] ?? [], $mounts);

        return null;
    }

    /**
     * @return (Closure(string): array{int, bool})|null
     */
    public function behaviorOf(string $job): ?Closure
    {
        return $this->behaviors[$job] ?? null;
    }

    /**
     * @return list<string>
     */
    public function hangingJobs(): array
    {
        return $this->hangingJobs;
    }

    /**
     * @param list<string>                                $entrypoint
     * @param list<array{Source: string, Target: string}> $mounts
     */
    private function record(string $job, array $entrypoint, array $mounts): void
    {
        if ('intakt-mount-probe' !== ($entrypoint[3] ?? null) || 1 !== count($mounts)) {
            return;
        }

        $this->behaviors[$job] = $this->playedRun($entrypoint, $mounts[0], $job);
        $this->hangingJobs = $this->hanging ? [...$this->hangingJobs, $job] : $this->hangingJobs;
    }

    /**
     * @param list<string>                          $entrypoint
     * @param array{Source: string, Target: string} $mount
     *
     * @return Closure(string): array{int, bool}
     */
    // Read when the container starts, and only through its one mount, so a marker written after the start or outside the mount is not seen.
    private function playedRun(array $entrypoint, array $mount, string $job): Closure
    {
        [$marker, $token] = [$entrypoint[4] ?? '', $entrypoint[5] ?? ''];

        return function (string $output) use ($marker, $token, $mount, $job): array {
            ($this->onStart)($job);

            return [$this->sees($mount, $marker) && $token."\n" === file_get_contents($marker) ? 0 : 1, false];
        };
    }

    /**
     * @param array{Source: string, Target: string} $mount
     */
    private function sees(array $mount, string $marker): bool
    {
        return !in_array($mount['Source'], $this->hidden, true) && str_starts_with($marker, $mount['Target'].'/') && is_file($marker);
    }
}
