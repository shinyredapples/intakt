<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\ListedAccounts;
use Intakt\Core\Ai\Contract\Provider;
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

// Only the pieces that have a reading today, because the boot gate, the sandbox, package installs and the limits have no source yet and add their own pieces when they do.
final readonly class HealthReading
{
    private const string THREADS = 'Worker threads';
    private const string METRICS = 'Server metrics';
    private const string HUB = 'Hub';
    private const string FORGE = 'Forge';

    public function __construct(
        private ServerStatus $server,
        private RememberedForgeVerdict $forge,
        private ListedAccounts $accounts,
        private CodexLoginState $logins,
        private Redactor $redactor,
        private HealthSince $since,
    ) {
    }

    public function now(): Health
    {
        $pieces = [...$this->serverPieces(), $this->forgePiece(), ...$this->loginPieces()];

        return new Health(array_map($this->since->of(...), array_map($this->redacted(...), $pieces)));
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
            return array_map(static fn (string $name): HealthPiece => HealthPiece::broken($name, $refused->getMessage()), [self::THREADS, self::METRICS, self::HUB]);
        }

        $checks = InfrastructureChecks::of($reading);

        return [
            $this->checked(self::THREADS, $checks->threads, static fn (WorkerThreads $threads): string => $threads->busy.' busy, '.$threads->idle.' idle.'),
            $this->checked(self::METRICS, $checks->metrics, static fn (ServerMetrics $metrics): string => 'Queue depth '.$metrics->queueDepth.', '.$metrics->workerRestarts.' worker restarts.'),
            $this->checked(self::HUB, $checks->hub, static fn (HubHealth $hub): string => ucfirst($hub->value).'.'),
        ];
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
            return HealthPiece::broken($name, $check->problem, $check->fix);
        }

        return HealthPiece::working($name, $check->presented($working, static fn (string $reason): string => $reason));
    }

    private function forgePiece(): HealthPiece
    {
        $verdict = $this->forge->latest();

        return match (true) {
            !$verdict instanceof ForgeConnectionVerdict => HealthPiece::idle(self::FORGE, 'Checking now.'),
            null !== $verdict->problem => HealthPiece::broken(self::FORGE, $verdict->problem, $verdict->fix),
            // Idle, because without an App nothing was asked of the forge.
            !$verdict->configured => HealthPiece::idle(self::FORGE, 'No GitHub App is configured, so nothing is asked of the forge.'),
            default => HealthPiece::working(self::FORGE, 'Connected.'),
        };
    }

    /**
     * @return list<HealthPiece>
     */
    private function loginPieces(): array
    {
        return array_map($this->loginPiece(...), $this->accounts->of(Provider::Codex));
    }

    private function loginPiece(Account $account): HealthPiece
    {
        $name = 'Account login: '.$account->name;

        if ($this->logins->hasLogin($account->name)) {
            return HealthPiece::working($name, 'Signed in.');
        }

        return HealthPiece::broken($name, 'The account has no usable Codex login.', 'Copy its auth.json to var/codex/logins/'.$account->name.'/auth.json.');
    }

    // Redacted because a cause quotes an exception or an answer from outside, which can carry a credential, as the board does.
    private function redacted(HealthPiece $piece): HealthPiece
    {
        return $piece->withDetail($this->redactor->redact($piece->detail));
    }
}
