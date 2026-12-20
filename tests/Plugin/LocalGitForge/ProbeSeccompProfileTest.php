<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;

// The release ships the profile CI proves the probe sandbox with, so this test fails when the two copies drift apart (#5311).
#[CoversNothing]
final class ProbeSeccompProfileTest extends TestCase
{
    public function testTheShippedProbeSeccompProfileIsByteIdenticalToTheCiProfile(): void
    {
        $root = dirname(__DIR__, 3);
        $files = new Filesystem();

        self::assertSame(
            $files->readFile($root.'/.github/ci/seccomp-userns.json'),
            $files->readFile($root.'/docker/seccomp-probe.json'),
        );
    }
}
