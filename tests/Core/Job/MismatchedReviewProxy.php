<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Intakt\Core\Ai\Contract\Account;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\CodexLoginState;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ai\Infrastructure\AccountFailoverPlatform;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Ai\Infrastructure\TierPlatform;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxyHandler;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Core\Platform\Contract\QueuedMessages;
use Intakt\Tests\Core\Ai\Infrastructure\AccountWindowsOnAClock;
use Intakt\Tests\Core\Ai\Infrastructure\NoPinnedProviderCooldowns;
use Intakt\Tests\Core\Ai\Infrastructure\OwnersOrderRanking;
use Intakt\Tests\Core\Budget\PicksInMemory;
use LogicException;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\AI\Platform\Test\MockPlatformFactory;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\ErrorHandler\BufferingLogger;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The shipped check over an engine that holds only an image of an earlier release, as an update leaves it, with a queue that keeps the build until the test plays its worker. Only the panels of the project alpha have reviewers.
final class MismatchedReviewProxy implements CliCallSites, CodexLoginState, QueuedMessages, MessageBusInterface
{
    public const string PROJECT_IN_JOBS = 'alpha';
    public const string PROJECT_IN_PROCESS = 'beta';

    public readonly FakeDockerEngine $engine;

    /** @var list<object> */
    public array $queued = [];

    // Runs once after the queue was read and before the reader learns the answer, so a test forces another start in between.
    public ?Closure $afterTheNextLook = null;

    // The tiers the panels of alpha reach now, so a test can take one away while a reviewer on it is still queued.
    /** @var list<Tier> */
    public array $reviewerTiers = [Tier::Standard];

    public bool $hasACodexLogin = true;
    public readonly AccountWindowsOnAClock $cooldowns;
    public readonly BufferingLogger $log;

    private readonly EgressProxyImage $image;
    private readonly LockFactory $locks;
    private readonly MockClock $clock;

    public function __construct(string $sources = ShippedEgressProxyImage::SOURCES)
    {
        $this->engine = new FakeDockerEngine();
        $this->engine->images->holdOnly('intakt-egress-proxy');
        $this->locks = new LockFactory(new InMemoryStore());
        $this->clock = new MockClock();
        $this->cooldowns = new AccountWindowsOnAClock($this->clock, array_fill_keys(array_column(Provider::cases(), 'value'), [Account::DEFAULT]));
        $this->log = new BufferingLogger();
        $this->image = new EgressProxyImage($this->dockerEngine(), $this->locks, $this->clock, 'intakt-egress-proxy', $sources);
    }

    public function check(?TierResolver $tiers = null, ?string $engine = 'docker'): ReviewProxyCheck
    {
        $tiers ??= self::tiersOf(self::PROJECT_IN_JOBS, self::PROJECT_IN_PROCESS);

        return new ReviewProxyCheck($tiers, $this->selectionOf($tiers), $this, $this->image, $this, $this, $this->locks, new ContainerEngine($engine));
    }

    // The shipped selection, because the check must follow its rule and not a copy of it. Only Codex has a platform of its own, because only a Codex account can be listed without a login.
    public function selectionOf(TierResolver $tiers): TierPlatform
    {
        $codex = fn (): AccountFailoverPlatform => new AccountFailoverPlatform(Provider::Codex, [Account::DEFAULT => MockPlatformFactory::createPlatform('')], $this->cooldowns, $this->clock, $this->log, new NoPinnedProviderCooldowns(), new OwnersOrderRanking(), new PicksInMemory(), $this);

        return new TierPlatform($tiers, new ServiceLocator([Provider::Codex->value => $codex]), $this->cooldowns, $this->log, $this->clock);
    }

    public function hasLogin(string $account): bool
    {
        return $this->hasACodexLogin;
    }

    // Every project on Claude Code, because the call sites above decide alone which of them reviews in a job.
    public static function tiersOf(string ...$projects): TierResolver
    {
        return self::tiers($projects, [Provider::ClaudeCode]);
    }

    // The own provider is disabled as an install without its login disables it, so only the substitute can answer.
    public static function tiersAnsweredBy(Provider $substitute): TierResolver
    {
        return self::tiers([self::PROJECT_IN_JOBS], [Provider::ClaudeCode, $substitute], [Provider::ClaudeCode->value => 'It has no login.']);
    }

    // Every provider enabled, so the logins and cooldowns decide who answers.
    public static function tiersOn(Provider $own, Provider ...$substitutes): TierResolver
    {
        return self::tiers([self::PROJECT_IN_JOBS], [$own, ...array_values($substitutes)]);
    }

    // One tier in Intakt's own process beside one in a job, because a panel can reach both and a round use only the first.
    public static function tiersOfAnApiAndACli(): TierResolver
    {
        return new ConfiguredTierResolver([self::PROJECT_IN_JOBS => ['tiers' => [
            Tier::Standard->value => ['provider' => Provider::Anthropic->value, 'model' => 'model'],
            Tier::Strong->value => ['provider' => Provider::Codex->value, 'model' => 'model'],
        ]]], []);
    }

    // The name a release's own sources give its image, asked of an engine that has every image, so nothing is built.
    public static function releaseImage(): string
    {
        $engine = new DockerEngine(new FakeDockerEngine()->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));

        return ShippedEgressProxyImage::on($engine)->ready();
    }

    public function runTheQueuedBuild(LoggerInterface $logger = new NullLogger()): void
    {
        new PrepareReviewProxyHandler($this->image, $logger)();
        $this->queued = [];
    }

    public function dockerEngine(): DockerEngine
    {
        return new DockerEngine($this->engine->client(), FakeDockerEngine::SOCKET, new JobInstall(FakeDockerEngine::INSTALL));
    }

    public function of(string $project, Tier $tier): array
    {
        throw new LogicException('The check asks only which reviewers go to a job, because the call sites of a tier on an API provider are empty.');
    }

    public function sendsReviewersToAJob(string $project, Tier $tier): bool
    {
        return self::PROJECT_IN_JOBS === $project && in_array($tier, $this->reviewerTiers, true);
    }

    public function holdOneMentioning(string $text, Closure $names): bool
    {
        $held = array_any($this->queued, static fn (object $message): bool => str_contains($message::class, $text) && $names($message));
        $interlude = $this->afterTheNextLook;
        $this->afterTheNextLook = null;

        if ($interlude instanceof Closure) {
            $interlude();
        }

        return $held;
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }

    // The first provider is the tier's own and the rest are its substitutes, because the configuration lists them in that order.
    /**
     * @param array<string>            $projects
     * @param non-empty-list<Provider> $providers
     * @param array<string, string>    $disabled
     */
    private static function tiers(array $projects, array $providers, array $disabled = []): TierResolver
    {
        $models = array_map(static fn (Provider $provider): array => ['provider' => $provider->value, 'model' => 'model'], $providers);
        $standard = [...$models[0], 'substitutes' => array_slice($models, 1)];

        return new ConfiguredTierResolver(array_fill_keys($projects, ['tiers' => [Tier::Standard->value => $standard]]), $disabled);
    }
}
