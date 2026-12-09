<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressHosts;
use Intakt\Core\Job\Contract\JobCommand;
use Intakt\Core\Job\Contract\JobEgress;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobLimits;
use Intakt\Core\Job\Contract\JobServices;
use Intakt\Core\Job\Contract\JobSpec;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressLog;
use Intakt\Core\Job\Infrastructure\EgressProxy;
use Intakt\Core\Job\Infrastructure\EgressProxyDefinition;
use Intakt\Core\Job\Infrastructure\EgressRoute;
use Intakt\Core\Job\Infrastructure\EngineAnswer;
use Intakt\Core\Job\Infrastructure\JobLedger;
use Intakt\Tests\Plugin\SymfonyAiVendor\InMemoryLedger;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpClient\HttpClient;

// The real proxy image on a real engine, because a fake engine accepted a tmpfs the proxy user could not write (#4659).
#[CoversClass(EgressProxy::class)]
#[CoversClass(EgressProxyDefinition::class)]
#[UsesClass(DockerEngine::class)]
#[UsesClass(DockerEngineFailed::class)]
#[UsesClass(EgressHosts::class)]
#[UsesClass(EgressRoute::class)]
#[UsesClass(EngineAnswer::class)]
#[UsesClass(JobEgress::class)]
#[UsesClass(JobId::class)]
#[UsesClass(JobLedger::class)]
#[UsesClass(JobLimits::class)]
#[UsesClass(JobSpec::class)]
final class EgressProxyOnDockerEngineTest extends TestCase
{
    private const string SOCKET = '/var/run/docker.sock';
    private const string IMAGE = 'intakt-egress-proxy';

    public function testTheProxyStartsAndRefusesAHostThatIsNotOnItsList(): void
    {
        $engine = $this->engine();
        $proxy = new EgressProxy($engine, new EgressProxyDefinition(self::IMAGE), new EgressLog(), new JobLedger(new InMemoryLedger()), new NativeClock());
        $spec = new JobSpec(new JobId('egress-check-'.bin2hex(random_bytes(4))), self::IMAGE, new JobCommand('true'), [], new JobLimits(64 * 1024 * 1024, 0.5, 60), JobEgress::to(new EgressHosts('api.vendor.example')));
        $client = 'intakt-egress-client-'.$spec->id->value;

        try {
            $route = $proxy->open($spec);
            $engine->start($engine->create($client, $this->clientOn($route->networkMode, $spec->id)));
            $engine->waitForExit($client, 30.0);

            self::assertStringContainsString('HTTP/1.1 403', $engine->logs($client, 5));
        } finally {
            $engine->remove($client);
            $proxy->close($spec);
        }
    }

    private function engine(): DockerEngine
    {
        if (!is_writable(self::SOCKET)) {
            self::markTestSkipped('Needs a Docker Engine at /var/run/docker.sock.');
        }

        $engine = new DockerEngine(HttpClient::create(), self::SOCKET);

        try {
            $engine->imageId(self::IMAGE);
        } catch (DockerEngineFailed) {
            self::markTestSkipped('Needs the proxy image: docker build -t intakt-egress-proxy docker/egress-proxy');
        }

        return $engine;
    }

    /**
     * @return array<string, mixed>
     */
    // The proxy's own image, because it has bash for /dev/tcp; the client asks for a tunnel to a host off the list and prints the answer's status line.
    private function clientOn(string $network, JobId $job): array
    {
        return [
            'Image' => self::IMAGE,
            'Entrypoint' => ['bash', '-c', sprintf('exec 3<>/dev/tcp/%s/%d && printf "CONNECT outside.example:443 HTTP/1.1\r\nHost: outside.example:443\r\n\r\n" >&3 && head -n 1 <&3', EgressProxyDefinition::ALIAS, EgressProxyDefinition::PORT)],
            'Labels' => [JobServices::JOB_LABEL => $job->value],
            'HostConfig' => ['ReadonlyRootfs' => true, 'NetworkMode' => $network, 'CapDrop' => ['ALL'], 'SecurityOpt' => ['no-new-privileges']],
        ];
    }
}
