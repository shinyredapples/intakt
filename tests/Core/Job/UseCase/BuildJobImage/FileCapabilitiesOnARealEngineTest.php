<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job\UseCase\BuildJobImage;

use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Infrastructure\EgressRoute;
use Intakt\Core\Job\Infrastructure\JobContainerDefinition;
use Intakt\Core\Job\Infrastructure\JobContainerRequest;
use Intakt\Core\Job\UseCase\BuildJobImage\JobTools;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

// On a real engine, because only the kernel refuses to exec a file with file capabilities under the job container's security options (#4714); skipped where no Docker engine answers, as in CI's test container.
#[CoversClass(JobTools::class)]
#[UsesClass(EgressRoute::class)]
#[UsesClass(JobContainerDefinition::class)]
#[UsesClass(JobContainerRequest::class)]
#[UsesClass(JobCommand::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobSpec::class)]
final class FileCapabilitiesOnARealEngineTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../../..';
    private const string TAG = 'intakt-test/file-capabilities:4714';

    private string $docker = '';
    private string $context = '';

    public function testFrankenPhpOfTheReleaseBaseRunsUnderTheJobContainersSecurityOptionsOnceTheStepRan(): void
    {
        $this->build(implode("\n", [
            'FROM '.$this->releaseBase(),
            'USER root',
            'RUN apt-get update && apt-get install -y --no-install-recommends libcap2-bin && rm -rf /var/lib/apt/lists/*',
            ...JobTools::withoutFileCapabilities(),
            '',
        ]));

        $run = $this->docker(['run', '--rm', ...$this->jobSecurityOptions(), '--entrypoint', 'frankenphp', self::TAG, 'version'], 60);

        self::assertSame(0, $run->getExitCode(), $run->getErrorOutput());
        self::assertStringContainsString('FrankenPHP', $run->getOutput());
    }

    protected function setUp(): void
    {
        $docker = new ExecutableFinder()->find('docker');

        if (null === $docker || 0 !== new Process([$docker, 'info'])->setTimeout(30)->run()) {
            self::markTestSkipped('No Docker engine answers here, so the kernel\'s refusal cannot be shown.');
        }

        $this->docker = $docker;
        $this->context = sys_get_temp_dir().'/intakt-file-capabilities-'.bin2hex(random_bytes(8));
    }

    protected function tearDown(): void
    {
        if ('' !== $this->docker) {
            new Process([$this->docker, 'image', 'rm', '--force', self::TAG])->setTimeout(60)->run();
        }

        new Filesystem()->remove($this->context);
    }

    // The base of the release image, which the review job image of Intakt itself extends, so a new base that brings a file capability fails here.
    private function releaseBase(): string
    {
        self::assertSame(1, preg_match('/^FROM (\S+) AS base$/m', new Filesystem()->readFile(self::ROOT.'/Dockerfile'), $from));

        return $from[1];
    }

    private function build(string $dockerfile): void
    {
        new Filesystem()->dumpFile($this->context.'/Dockerfile', $dockerfile);
        $build = $this->docker(['build', '--quiet', '--tag', self::TAG, $this->context], 600);

        self::assertSame(0, $build->getExitCode(), $build->getErrorOutput());
    }

    /**
     * @return list<string>
     */
    // Read from the definition every job container is created with, so the test follows a change to it.
    private function jobSecurityOptions(): array
    {
        $spec = new JobSpec(new JobId('capabilities-1'), self::TAG, new JobCommand('true'), [], new JobLimits(256 * 1024 * 1024, 1.0, 60), JobEgress::none());
        $definition = new JobContainerDefinition(self::ROOT.'/docker/job/start-check.sh')->of($spec, $this->context, EgressRoute::none())->definition;
        $host = $definition['HostConfig'];
        self::assertIsArray($host);
        self::assertIsString($definition['User']);
        self::assertIsArray($host['CapDrop']);
        self::assertIsArray($host['SecurityOpt']);

        return [
            '--user', $definition['User'],
            '--read-only',
            '--network', 'none',
            ...array_merge([], ...array_map(static fn (mixed $capability): array => ['--cap-drop', (string) $capability], $host['CapDrop'])),
            ...array_merge([], ...array_map(static fn (mixed $option): array => ['--security-opt', (string) $option], $host['SecurityOpt'])),
        ];
    }

    /**
     * @param list<string> $arguments
     */
    private function docker(array $arguments, int $seconds): Process
    {
        $process = new Process([$this->docker, ...$arguments]);
        $process->setTimeout($seconds)->run();

        return $process;
    }
}
