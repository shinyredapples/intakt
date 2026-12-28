<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierInvoker;
use Intakt\Core\Ai\Contract\TierResolutionFailure;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\ContainerEngine;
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
        private TierInvoker $models,
        private CliCallSites $callSites,
        private EgressProxyImage $image,
        private QueuedMessages $messages,
        private MessageBusInterface $commands,
        private LockFactory $locks,
        private ContainerEngine $engine,
    ) {
    }

    public function problem(): ?ReviewProxyUnavailable
    {
        return array_any([...$this->tiers->projects()], $this->canReviewInAJob(...)) ? $this->problemOfTheImage() : null;
    }

    public function requireReadyFor(string $project, Tier ...$tiers): void
    {
        if ($this->reviewsGoToJobs() && array_any($tiers, fn (Tier $tier): bool => $this->isAnsweredByACli($project, $tier))) {
            $this->refuseWithoutTheImage();
        }
    }

    public function requireReadyForEveryPanelOf(string $project): void
    {
        $tiers = $this->reviewerTiers($project);

        if ([] !== $tiers && array_all($tiers, fn (Tier $tier): bool => $this->isAnsweredByACli($project, $tier))) {
            $this->refuseWithoutTheImage();
        }
    }

    public function queueBuildAfter(ReviewProxyUnavailable $refusal): void
    {
        if (null !== $refusal->command) {
            $this->queueTheBuild();
        }
    }

    // Asked per tier, because reviewers on an API provider run in Intakt's own process also on an install with an engine, and must not wait for an image they never use.
    private function canReviewInAJob(string $project): bool
    {
        return array_any($this->reviewerTiers($project), fn (Tier $tier): bool => $this->isAnsweredByACli($project, $tier));
    }

    /**
     * @return list<Tier>
     */
    private function reviewerTiers(string $project): array
    {
        return array_values(array_filter(Tier::cases(), fn (Tier $tier): bool => $this->callSites->sendsReviewersToAJob($project, $tier)));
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

    // Not a refused engine either, because its review fails on the setting itself and no image would help.
    private function reviewsGoToJobs(): bool
    {
        return !$this->engine->isLeftEmpty() && !$this->engine->isRefused();
    }

    // Asked of the model selection, because only it knows whether the tier's own provider or a substitute answers.
    private function isAnsweredByACli(string $project, Tier $tier): bool
    {
        try {
            $answering = $this->models->couldAnswer($project, $tier);
        } catch (TierResolutionFailure) {
            return false;
        }

        return array_any($answering, static fn (ResolvedModel $model): bool => null !== $model->provider->cliCommand());
    }

    /**
     * @throws ReviewProxyUnavailable
     */
    private function refuseWithoutTheImage(): void
    {
        $problem = $this->problemOfTheImage();

        if ($problem instanceof ReviewProxyUnavailable) {
            $this->queueBuildAfter($problem);

            throw $problem;
        }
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
