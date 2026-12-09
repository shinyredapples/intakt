<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Gates\GitleaksGate;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

// A verdict is published only after a gitleaks scan, so the app image ships the binary the CI image pins (#4660).
#[CoversNothing]
final class GitleaksDockerfileTest extends TestCase
{
    private const string STAGE = '/^FROM (ghcr\.io\/gitleaks\/gitleaks:v[\d.]+@sha256:[0-9a-f]{64}) AS gitleaks$/m';
    private const string VERSION_CHECK = '/^USER intakt\n(?:.*\n)*?RUN set -eu; \\\\\n\s+pinned="\$\(php -r \'([^\']+)\'\)"; \\\\\n\s+shipped="\$\(gitleaks version\)"; \\\\\n\s+test "\$\{shipped#v\}" = "\$pinned"/m';

    public function testTheAppImagePinsTheSameGitleaksTagAndDigestAsTheCiImage(): void
    {
        self::assertSame($this->gitleaksStage('.github/ci/Dockerfile'), $this->gitleaksStage('Dockerfile'));
    }

    public function testAnotherGitleaksTagIsAnotherPin(): void
    {
        $pin = $this->gitleaksStage('Dockerfile');

        self::assertNotSame($pin, $this->stageOf(str_replace(':v'.GitleaksGate::PINNED_VERSION.'@', ':v0.0.1@', $this->file('Dockerfile'))));
    }

    public function testAnotherGitleaksDigestIsAnotherPin(): void
    {
        $pin = $this->gitleaksStage('Dockerfile');

        self::assertNotSame($pin, $this->stageOf((string) preg_replace('/(gitleaks:v[\d.]+@sha256:)[0-9a-f]{64}/', '${1}'.str_repeat('0', 64), $this->file('Dockerfile'))));
    }

    public function testADockerfileWithoutAGitleaksStageHasNoPin(): void
    {
        self::assertNull($this->stageOf("FROM composer:2 AS composer\n"));
    }

    public function testTheFinalStagePutsGitleaksOnThePath(): void
    {
        self::assertMatchesRegularExpression('/^FROM base\n(?:.*\n)*COPY --from=gitleaks \/usr\/bin\/gitleaks \/usr\/local\/bin\/gitleaks$/m', $this->file('Dockerfile'));
    }

    // Because docker/smoke-test.sh takes the base image from the first FROM line.
    public function testFrankenPhpStaysTheFirstStage(): void
    {
        self::assertMatchesRegularExpression('/\AFROM dunglas\/frankenphp:|\A(?:#.*\n)+FROM dunglas\/frankenphp:/', $this->file('Dockerfile'));
    }

    public function testTheImageUserChecksTheShippedGitleaksVersionAtBuildTime(): void
    {
        self::assertMatchesRegularExpression(self::VERSION_CHECK, $this->file('Dockerfile'));
    }

    public function testTheBuildCheckExpectsTheVersionTheSecretsGatePins(): void
    {
        $process = new Process([PHP_BINARY, '-r', str_replace('/app/', dirname(__DIR__, 4).'/', $this->versionScript())]);

        $process->mustRun();

        self::assertSame(GitleaksGate::PINNED_VERSION, $process->getOutput());
    }

    private function gitleaksStage(string $path): string
    {
        $stage = $this->stageOf($this->file($path));

        if (null === $stage) {
            self::fail($path.' has no FROM line for the gitleaks image pinned by tag and digest AS gitleaks.');
        }

        return $stage;
    }

    private function file(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }

    private function stageOf(string $dockerfile): ?string
    {
        if (1 !== preg_match_all(self::STAGE, $dockerfile, $matches)) {
            return null;
        }

        return $matches[1][0];
    }

    private function versionScript(): string
    {
        if (1 !== preg_match(self::VERSION_CHECK, $this->file('Dockerfile'), $match)) {
            self::fail('Dockerfile runs no gitleaks version check as the image user.');
        }

        return $match[1];
    }
}
