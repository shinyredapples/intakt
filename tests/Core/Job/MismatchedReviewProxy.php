<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Ai\Infrastructure\ConfiguredTierResolver;
use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Job\Infrastructure\JobInstall;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\PrepareReviewProxyHandler;
use Intakt\Core\Job\UseCase\PrepareReviewProxy\ReviewProxyCheck;
use Intakt\Core\Platform\Contract\QueuedMessages;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

// The shipped check over an engine that holds only an image of an earlier release, as an update leaves it, with a queue that keeps the build until the test plays its worker. Only the project alpha reviews in a job.
final class MismatchedReviewProxy implements CliCallSites, QueuedMessages, MessageBusInterface
{
    public const string PROJECT_IN_JOBS = 'alpha';
    public const string PROJECT_IN_PROCESS = 'beta';

    public readonly FakeDockerEngine $engine;

    /** @var list<object> */
    public array $queued = [];

    // Runs once after the queue was read and before the reader learns the answer, so a test forces another start in between.
    public ?Closure $afterTheNextLook = null;

    private readonly EgressProxyImage $image;
    private readonly LockFactory $locks;

    public function __construct(string $sources = ShippedEgressProxyImage::SOURCES)
    {
        $this->engine = new FakeDockerEngine();
        $this->engine->images->holdOnly('intakt-egress-proxy');
        $this->locks = new LockFactory(new InMemoryStore());
        $this->image = new EgressProxyImage($this->dockerEngine(), $this->locks, new MockClock(), 'intakt-egress-proxy', $sources);
    }

    public function check(?TierResolver $tiers = null): ReviewProxyCheck
    {
        return new ReviewProxyCheck($tiers ?? self::tiersOf(self::PROJECT_IN_JOBS, self::PROJECT_IN_PROCESS), $this, $this->image, $this, $this, $this->locks);
    }

    // Every project on Claude Code, because the call sites above decide alone which of them reviews in a job.
    public static function tiersOf(string ...$projects): TierResolver
    {
        return self::tiers($projects);
    }

    // The own provider is disabled as an install without its login disables it, so only the substitute can answer.
    public static function tiersAnsweredBy(Provider $substitute): TierResolver
    {
        return self::tiers([self::PROJECT_IN_JOBS], [['provider' => $substitute->value, 'model' => 'substitute']], [Provider::ClaudeCode->value => 'It has no login.']);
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
        return Tier::Standard === $tier ? [
            new CliCallSite('sizing', CliCallLocation::InProcess),
            ...(self::PROJECT_IN_JOBS === $project ? [new CliCallSite('reviewer docs', CliCallLocation::ReviewJob)] : []),
        ] : [];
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

    /**
     * @param array<string>                                               $projects
     * @param list<array{provider: string, model: non-empty-string}>      $substitutes
     * @param array<string, string>                                       $disabled
     */
    private static function tiers(array $projects, array $substitutes = [], array $disabled = []): TierResolver
    {
        $standard = ['provider' => Provider::ClaudeCode->value, 'model' => 'own', 'substitutes' => $substitutes];

        return new ConfiguredTierResolver(array_fill_keys($projects, ['tiers' => [Tier::Standard->value => $standard]]), $disabled);
    }
}
