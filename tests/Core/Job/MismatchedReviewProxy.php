<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Closure;
use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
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

    private readonly EgressProxyImage $image;

    public function __construct(string $sources = ShippedEgressProxyImage::SOURCES)
    {
        $this->engine = new FakeDockerEngine();
        $this->engine->images->holdOnly('intakt-egress-proxy');
        $this->image = new EgressProxyImage($this->dockerEngine(), new LockFactory(new InMemoryStore()), new MockClock(), 'intakt-egress-proxy', $sources);
    }

    // The projects are the caller's, because only a test case can stub them.
    public function check(TierResolver $tiers): ReviewProxyCheck
    {
        return new ReviewProxyCheck($tiers, $this, $this->image, $this, $this);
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
        return array_any($this->queued, static fn (object $message): bool => str_contains($message::class, $text) && $names($message));
    }

    public function dispatch(object $message, array $stamps = []): Envelope
    {
        $this->queued[] = $message;

        return new Envelope($message, $stamps);
    }
}
