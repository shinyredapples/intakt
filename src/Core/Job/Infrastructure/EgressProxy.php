<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Closure;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\EgressRefusal;
use Intakt\Core\Job\Contract\JobId;
use Intakt\Core\Job\Contract\JobSpec;
use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use Throwable;

// One internal network and one proxy per job, so a job reaches only its own allowlist and never another job.
final readonly class EgressProxy
{
    // As long as the health check's start period, after which the engine would count a failed check against the proxy.
    private const int READY_SECONDS = 30;
    private const float POLL_SECONDS = 0.25;

    public function __construct(
        private DockerEngine $engine,
        private EgressProxyDefinition $definition,
        private EgressProxyImage $image,
        private EgressLog $log,
        private JobLedger $ledger,
        private ClockInterface $clock,
    ) {
    }

    // The image comes first, so a build that fails or takes minutes leaves no network behind. Each resource is removed by the id its create returned and only once that create succeeded, so a create the engine refuses for a name another install uses never removes that install's resource; the proxy and the job attach by that id too, because the engine does not keep network names unique.
    /**
     * @param Closure(EgressRoute): ContainerEnd $run
     */
    public function around(JobSpec $spec, Closure $run): ContainerEnd
    {
        if ($spec->egress->isNone()) {
            return $run(EgressRoute::none());
        }

        $image = $this->image->ready();
        $networkId = $this->engine->createNetwork($this->networkOf($spec->id), $spec->id);

        try {
            $result = $this->throughProxy($spec, $this->definition->of($spec, $networkId, $image), fn (): ContainerEnd => $run($this->routeOn($networkId)));
            // Boundary: the run's own failure, rethrown after a network cleanup that cannot replace it.
        } catch (Throwable $failure) {
            $this->removeNetworkAfterFailure($networkId);

            throw $failure;
        }

        $this->engine->removeNetwork($networkId);

        return $result;
    }

    private function networkOf(JobId $job): string
    {
        return 'intakt-job-'.$job->value;
    }

    private function routeOn(string $network): EgressRoute
    {
        return EgressRoute::through($network, sprintf('http://%s:%d', EgressProxyDefinition::ALIAS, EgressProxyDefinition::PORT));
    }

    // The log is read before the proxy is removed, because the engine keeps it only as long as the proxy.
    /**
     * @param array<string, mixed>    $definition
     * @param Closure(): ContainerEnd $run
     */
    private function throughProxy(JobSpec $spec, #[SensitiveParameter] array $definition, Closure $run): ContainerEnd
    {
        $proxy = $this->proxyOf($spec->id);
        $proxyId = $this->engine->create($proxy, $definition);

        try {
            $this->engine->start($proxyId);
            $this->awaitHealthy($proxy);
            $ended = $run();

            $log = $this->engine->logs($proxy, EgressLog::LINES);

            $read = $ended->withEgressRefusals($this->recordedRefusals($spec, $log))->limitedBy($this->log->limitIn($log));

            return $this->log->rejectsTheLoginIn($log) ? $read->withItsLoginRejected() : $read;
        } finally {
            $this->engine->remove($proxyId);
        }
    }

    private function proxyOf(JobId $job): string
    {
        return 'intakt-egress-'.$job->value;
    }

    // The engine reports a proxy started before Squid listens, and a proxy that stops on a bad config leaves the job without a way out and without a cause, so the job waits for its health check.
    private function awaitHealthy(string $proxy): void
    {
        $deadline = $this->clock->now()->modify(sprintf('+%d seconds', self::READY_SECONDS));

        $health = $this->engine->health($proxy);

        while (ContainerHealth::Starting === $health && $this->clock->now() < $deadline) {
            $this->clock->sleep(self::POLL_SECONDS);
            $health = $this->engine->health($proxy);
        }

        $reason = match ($health) {
            ContainerHealth::Healthy => null,
            ContainerHealth::Starting => sprintf('it was still starting after %d seconds', self::READY_SECONDS),
            ContainerHealth::Unhealthy => 'it is unhealthy',
            ContainerHealth::Stopped => 'it stopped',
        };

        if (null !== $reason) {
            throw DockerEngineFailed::proxyNotReady($proxy, $reason);
        }
    }

    // Returned as well as recorded, because the job's caller may read its failure from a refusal, and the ledger is history, not an answer.
    /**
     * @return list<EgressRefusal>
     */
    private function recordedRefusals(JobSpec $spec, string $log): array
    {
        $refusals = $this->log->refusalsIn($log, $spec->heldLogin);

        foreach ($refusals as $refusal) {
            $this->ledger->egressRefused($spec->id, $refusal);
        }

        return $refusals;
    }

    // A proxy the engine refused to remove stays attached, so the engine refuses the network too; the first failure is the cause and stays the one reported.
    private function removeNetworkAfterFailure(string $networkId): void
    {
        try {
            $this->engine->removeNetwork($networkId);
        } catch (DockerEngineFailed) {
        }
    }
}
