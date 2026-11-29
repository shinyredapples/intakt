<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Closure;
use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Domain\Health;
use Intakt\Core\Dashboard\Domain\HealthPiece;
use Intakt\Core\Platform\Contract\Redactor;
use Intakt\Core\Server\Contract\AdminApiNotOnLocalhost;
use Intakt\Core\Server\Contract\HubHealth;
use Intakt\Core\Server\Contract\InfrastructureCheck;
use Intakt\Core\Server\Contract\InfrastructureChecks;
use Intakt\Core\Server\Contract\ServerMetrics;
use Intakt\Core\Server\Contract\ServerStatus;
use Intakt\Core\Server\Contract\WorkerThreads;
use Intakt\Plugin\GitHubForge\Contract\ForgeConnectionVerdict;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// Only the pieces that have a reading today, because the boot gate, the sandbox, package installs and the limits have no source yet and add their own pieces when they do.
final readonly class HealthReading
{
    private const string THREADS = 'Worker threads';
    private const string METRICS = 'Server metrics';
    private const string HUB = 'Hub';
    private const string FORGE = 'Forge';
    // The board's row, because it shows the same server and forge reading with its figures.
    private const string INFRASTRUCTURE = '#infrastructure';

    public function __construct(
        private ServerStatus $server,
        private RememberedForgeVerdict $forge,
        private AccountLoginPieces $logins,
        private Redactor $redactor,
        private HealthSince $since,
        private UrlGeneratorInterface $urls,
        private HealthObservations $observations,
    ) {
    }

    public function now(): Health
    {
        $verdict = $this->forge->latest();

        return $this->observations->observed(new Health([
            ...array_map($this->tracked(...), $this->serverPieces()),
            // A check still running says nothing about the forge, so it neither starts nor ends the forge's failure clock.
            $verdict instanceof ForgeConnectionVerdict ? $this->tracked($this->forgePiece($verdict)) : HealthPiece::idle(self::FORGE, 'Checking now.'),
            ...array_map($this->tracked(...), $this->logins->now()),
        ]));
    }

    // Redacted because a cause or a fix quotes an exception or an answer from outside, which can carry a credential, as the board does.
    private function tracked(HealthPiece $piece): HealthPiece
    {
        return $this->since->of($piece->redactedBy($this->redactor->redact(...)));
    }

    // A refused admin API address shows as three broken pieces instead of failing the page, because Health is where the owner looks when something fails.
    /**
     * @return list<HealthPiece>
     */
    private function serverPieces(): array
    {
        try {
            $reading = $this->server->read();
        } catch (AdminApiNotOnLocalhost $refused) {
            return array_map(fn (string $name): HealthPiece => $this->onTheBoard(HealthPiece::broken($name, $refused->getMessage())), [self::THREADS, self::METRICS, self::HUB]);
        }

        $checks = InfrastructureChecks::of($reading);

        return [
            $this->checked(self::THREADS, $checks->threads, static fn (WorkerThreads $threads): string => $threads->busy.' busy, '.$threads->idle.' idle.'),
            $this->checked(self::METRICS, $checks->metrics, static fn (ServerMetrics $metrics): string => 'Queue depth '.$metrics->queueDepth.', '.$metrics->workerRestarts.' worker restarts.'),
            $this->checked(self::HUB, $checks->hub, static fn (HubHealth $hub): string => ucfirst($hub->value).'.'),
        ];
    }

    private function onTheBoard(HealthPiece $piece): HealthPiece
    {
        // With the board flag, because a phone would otherwise land on Waiting on you and never reach the row.
        return $piece->detailedAt($this->urls->generate(DashboardRoutes::SHOW_BOARD, [DashboardRoutes::BOARD_FLAG => 1]).self::INFRASTRUCTURE);
    }

    /**
     * @template T of WorkerThreads|ServerMetrics|HubHealth
     *
     * @param InfrastructureCheck<T> $check
     * @param Closure(T): string     $working
     */
    private function checked(string $name, InfrastructureCheck $check, Closure $working): HealthPiece
    {
        if (null !== $check->problem) {
            return $this->onTheBoard(HealthPiece::broken($name, $check->problem, $check->fix));
        }

        return HealthPiece::working($name, $check->presented($working, static fn (string $reason): string => $reason));
    }

    private function forgePiece(ForgeConnectionVerdict $verdict): HealthPiece
    {
        return match (true) {
            null !== $verdict->problem => $this->onTheBoard(HealthPiece::broken(self::FORGE, $verdict->problem, $verdict->fix)),
            // Idle, because without an App nothing was asked of the forge.
            !$verdict->configured => HealthPiece::idle(self::FORGE, 'No GitHub App is configured, so nothing is asked of the forge.'),
            default => HealthPiece::working(self::FORGE, 'Connected.'),
        };
    }
}
