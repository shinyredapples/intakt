<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Platform\Contract\QueuedMessages;
use ReflectionClass;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class ReviewProxyCheck implements ReviewProxy
{
    private const string QUEUE_LOCK = 'review-proxy-build-queue';

    public function __construct(
        private TierResolver $tiers,
        private CliCallSites $callSites,
        private EgressProxyImage $image,
        private QueuedMessages $messages,
        private MessageBusInterface $commands,
        private LockFactory $locks,
    ) {
    }

    public function problem(): ?ReviewProxyUnavailable
    {
        return array_any([...$this->tiers->projects()], $this->reviewsInAJob(...)) ? $this->problemOfTheImage() : null;
    }

    public function requireReadyFor(string $project): void
    {
        $problem = $this->reviewsInAJob($project) ? $this->problemOfTheImage() : null;

        if (!$problem instanceof ReviewProxyUnavailable) {
            return;
        }

        if (null !== $problem->command) {
            $this->queueTheBuild();
        }

        throw $problem;
    }

    // Asked of the configuration, because reviewers on an API provider run in Intakt's own process also on an install with an engine, and must not wait for an image they never use.
    private function reviewsInAJob(string $project): bool
    {
        return array_any(Tier::cases(), fn (Tier $tier): bool => array_any(
            $this->callSites->of($project, $tier),
            static fn (CliCallSite $site): bool => CliCallLocation::ReviewJob === $site->location,
        ) && $this->canAnswerFromAJob($project, $tier));
    }

    // Asked beside the call sites, because they name the tier's own provider also when it is disabled, and then only a substitute answers, which needs the image only when it is a subscription CLI too.
    private function canAnswerFromAJob(string $project, Tier $tier): bool
    {
        try {
            $own = $this->tiers->configured($project, $tier);
            $answering = $this->tiers->isDisabled($own->provider) ? $this->tiers->substitutes($project, $tier) : [$own];
        } catch (TierResolutionFailure) {
            return false;
        }

        return array_any($answering, static fn (ResolvedModel $model): bool => null !== $model->provider->cliCommand());
    }

    private function problemOfTheImage(): ?ReviewProxyUnavailable
    {
        try {
            $missing = $this->image->missing();
        } catch (DockerEngineFailed $failure) {
            return ReviewProxyUnavailable::unknown($failure);
        }

        return null === $missing ? null : ReviewProxyUnavailable::imageMissing($missing);
    }

    // One in the queue at a time, waiting or run by a worker, because every head, reviewer and press that asks meanwhile would otherwise add a build of its own. Under a lock, because two starts that both find the queue empty would each add one, and not waited for, because whoever holds it is queueing the build.
    private function queueTheBuild(): void
    {
        $lock = $this->locks->createLock(self::QUEUE_LOCK);

        if (!$lock->acquire()) {
            return;
        }

        try {
            $this->queueUnlessQueued();
        } finally {
            $lock->release();
        }
    }

    private function queueUnlessQueued(): void
    {
        $name = new ReflectionClass(PrepareReviewProxy::class)->getShortName();

        if (!$this->messages->holdOneMentioning($name, static fn (object $message): bool => $message instanceof PrepareReviewProxy)) {
            $this->commands->dispatch(new PrepareReviewProxy());
        }
    }
}
