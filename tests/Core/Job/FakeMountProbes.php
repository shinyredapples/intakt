<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;

// Plays the engine's side of a mount probe: a bind source its host lacks, a folder its host has but holds other files, and a probe that never ends.
final class FakeMountProbes
{
    /** @var list<string> */
    private array $refused = [];

    /** @var list<string> */
    private array $hidden = [];

    private bool $hanging = false;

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

    public function hangs(): bool
    {
        return $this->hanging;
    }

    /**
     * @param list<array{Source: string, Target: string}> $mounts
     */
    // Worded as the engine words it when a bind mount's source is missing on its host.
    public function refusalOf(array $mounts): ?string
    {
        foreach ($mounts as $mount) {
            if (in_array($mount['Source'], $this->refused, true)) {
                return 'invalid mount config for type "bind": bind source path does not exist: '.$mount['Source'];
            }
        }

        return null;
    }

    /**
     * @param list<string>                                $entrypoint
     * @param list<array{Source: string, Target: string}> $mounts
     */
    public function isProbe(array $entrypoint, array $mounts): bool
    {
        return 'intakt-mount-probe' === ($entrypoint[3] ?? null) && 1 === count($mounts);
    }

    /**
     * @param list<string>                                $entrypoint
     * @param list<array{Source: string, Target: string}> $mounts
     *
     * @return Closure(string): array{int, bool}
     */
    // Read when the container starts, and only through its one mount, so a marker written after the start or outside the mount is not seen.
    public function behaviorOf(array $entrypoint, array $mounts, string $job): Closure
    {
        [$marker, $token] = [$entrypoint[4] ?? '', $entrypoint[5] ?? ''];
        $mount = $mounts[0];

        return function (string $output) use ($mount, $marker, $token, $job): array {
            ($this->onStart)($job);

            return [$this->sees($mount, $marker) && $token."\n" === file_get_contents($marker) ? 0 : 1, false];
        };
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
     * @param array{Source: string, Target: string} $mount
     */
    private function sees(array $mount, string $marker): bool
    {
        return !in_array($mount['Source'], $this->hidden, true) && str_starts_with($marker, $mount['Target'].'/') && is_file($marker);
    }
}
