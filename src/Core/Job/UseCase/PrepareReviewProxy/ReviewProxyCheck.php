<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\CliCallSites;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\ReviewProxy;
use Intakt\Core\Job\Contract\ReviewProxyUnavailable;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Platform\Contract\QueuedMessages;
use ReflectionClass;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class ReviewProxyCheck implements ReviewProxy
{
    public function __construct(
        private TierResolver $tiers,
        private CliCallSites $callSites,
        private EgressProxyImage $image,
        private QueuedMessages $messages,
        private MessageBusInterface $commands,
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
        ));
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

    // One in the queue at a time, waiting or run by a worker, because every head, reviewer and press that asks meanwhile would otherwise add a build of its own.
    private function queueTheBuild(): void
    {
        $name = new ReflectionClass(PrepareReviewProxy::class)->getShortName();

        if (!$this->messages->holdOneMentioning($name, static fn (object $message): bool => $message instanceof PrepareReviewProxy)) {
            $this->commands->dispatch(new PrepareReviewProxy());
        }
    }
}
