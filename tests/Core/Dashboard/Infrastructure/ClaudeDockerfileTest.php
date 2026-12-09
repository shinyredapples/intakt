<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Job\UseCase\BuildJobImage\CliManifest;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

// A judge on claude_code calls the CLI in Intakt's own container, so the app image ships the claude CLI a job image installs (#4713).
#[CoversNothing]
final class ClaudeDockerfileTest extends TestCase
{
    private const string PACKAGE = '@anthropic-ai/claude-code';
    private const string LOOKUP = '/^FROM base AS claude\nCOPY docker\/job\/cli\/package-lock\.json \/tmp\/claude\/\nRUN set -eu; \\\\\n(?:.*\n)*?\s+package="\$\(php -r \'([^\']+)\' "\$arch"\)"; \\\\$/m';
    private const string VERSION_CHECK = '/^USER intakt\n(?:.*\n)*?RUN set -eu; \\\\\n\s+pinned="\$\(php -r \'([^\']+)\'\)"; \\\\\n\s+shipped="\$\(claude --version\)"; \\\\\n\s+test "\$\{shipped%% \*\}" = "\$pinned"/m';

    public function testTheFinalStagePutsClaudeOnThePath(): void
    {
        self::assertMatchesRegularExpression('/^FROM base\n(?:.*\n)*COPY --from=claude \/usr\/local\/bin\/claude \/usr\/local\/bin\/claude$/m', $this->file('Dockerfile'));
    }

    public function testTheClaudeStageChecksTheDownloadAgainstTheLockIntegrity(): void
    {
        self::assertMatchesRegularExpression('/^FROM base AS claude\n(?:.*\n)*?\s+php -r \'exit\(base64_encode\(hash_file\("sha512", \$argv\[1\], true\)\) === \$argv\[2\] \? 0 : 1\);\' claude\.tgz "\$\{package#\* \}" \|\|/m', $this->file('Dockerfile'));
    }

    #[TestWith(['x64'])]
    #[TestWith(['arm64'])]
    public function testTheStageFindsTheNativePackageOfTheJobImageVersion(string $arch): void
    {
        $process = $this->lookup($arch, dirname(__DIR__, 4).'/docker/job/cli');

        $process->mustRun();

        [$url, $integrity] = explode(' ', $process->getOutput());
        self::assertSame(sprintf('https://registry.npmjs.org/%1$s-linux-%2$s/-/claude-code-linux-%2$s-%3$s.tgz', self::PACKAGE, $arch, $this->pinned()), $url);
        self::assertSame(64, strlen((string) base64_decode($integrity, true)));
    }

    public function testALockWithoutTheNativePackageStopsTheBuild(): void
    {
        $folder = sys_get_temp_dir().'/claude-lock-'.bin2hex(random_bytes(4));
        mkdir($folder);
        file_put_contents($folder.'/package-lock.json', '{"packages": {"node_modules/@anthropic-ai/claude-code-linux-x64": {"resolved": "https://example.com/claude.tgz", "integrity": "sha512-AA=="}}}');

        try {
            $process = $this->lookup('x64', $folder);
            $process->run();
        } finally {
            unlink($folder.'/package-lock.json');
            rmdir($folder);
        }

        self::assertSame(1, $process->getExitCode());
        self::assertStringContainsString('resolves no claude CLI package for linux-x64', $process->getErrorOutput());
    }

    public function testTheImageUserChecksTheShippedClaudeVersionAtBuildTime(): void
    {
        if (1 !== preg_match(self::VERSION_CHECK, $this->file('Dockerfile'), $match)) {
            self::fail('Dockerfile runs no claude version check as the image user.');
        }

        $process = new Process([PHP_BINARY, '-r', str_replace('/app/', dirname(__DIR__, 4).'/', $match[1])]);
        $process->mustRun();

        self::assertSame($this->pinned(), $process->getOutput());
    }

    private function lookup(string $arch, string $folder): Process
    {
        if (1 !== preg_match(self::LOOKUP, $this->file('Dockerfile'), $match)) {
            self::fail('Dockerfile has no claude stage that looks the package up in docker/job/cli/package-lock.json.');
        }

        return new Process([PHP_BINARY, '-r', $match[1], $arch], $folder);
    }

    private function pinned(): string
    {
        $manifest = json_decode($this->file('docker/job/cli/package.json'), true, 512, JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertIsArray($manifest['dependencies'] ?? null);
        self::assertSame(dirname(__DIR__, 4).'/docker/job/cli/package.json', realpath(CliManifest::PATH));
        $version = $manifest['dependencies'][self::PACKAGE] ?? null;
        self::assertIsString($version);

        return $version;
    }

    private function file(string $path): string
    {
        $contents = file_get_contents(dirname(__DIR__, 4).'/'.$path);
        self::assertIsString($contents);

        return $contents;
    }
}
