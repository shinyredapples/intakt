<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\JobCause;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobEnd;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobMountProbe;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Infrastructure\ContainerEnd;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\DockerJobMountProbe;
use Intakt\Core\Job\Infrastructure\EgressProxy;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;

// The container's own services on an engine that holds only an image built by hand for an earlier release, as an updated install finds it.
#[CoversClass(EgressProxyImage::class)]
#[UsesClass(EgressProxy::class)]
#[UsesClass(DockerJobMountProbe::class)]
#[UsesClass(DockerEngine::class)]
final class EgressProxyImageInTheContainerTest extends KernelTestCase
{
    private FakeDockerEngine $engine;
    private string $shipped;

    public function testTheProxyOfAJobRunsInTheImageOfTheShippedSources(): void
    {
        $proxy = self::getContainer()->get(EgressProxy::class);
        self::assertInstanceOf(EgressProxy::class, $proxy);
        $spec = new JobSpec(new JobId('review-1'), 'sample:latest', new JobCommand('true'), [], new JobLimits(512 * 1024 * 1024, 1.0, 60), JobEgress::to(new EgressHosts('api.vendor.example')));

        $proxy->around($spec, static fn (): ContainerEnd => new ContainerEnd(new JobEnd(JobCause::Exited, 0), '', ''));

        self::assertSame($this->shipped, $this->engine->proxyDefinitionOf('review-1')['Image']);
        self::assertSame([$this->shipped], $this->engine->images->asked());
    }

    public function testTheMountProbeAsksForTheImageOfTheShippedSources(): void
    {
        $probe = self::getContainer()->get(JobMountProbe::class);
        self::assertInstanceOf(DockerJobMountProbe::class, $probe);

        $probe->probeEveryFolder();

        self::assertSame([$this->shipped], $this->engine->images->asked());
    }

    protected function setUp(): void
    {
        $this->engine = new FakeDockerEngine();
        $engine = new DockerEngine($this->engine->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
        $this->shipped = ShippedEgressProxyImage::on($engine)->ready();
        $this->engine->images->holdOnly('intakt-egress-proxy');
        self::getContainer()->set(DockerEngine::class, $engine);
    }
}
