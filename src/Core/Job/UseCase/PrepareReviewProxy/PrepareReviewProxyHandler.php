<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\PrepareReviewProxy;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Intakt\Core\Platform\Contract\AsCommandHandler;
use Psr\Log\LoggerInterface;

#[AsCommandHandler(handles: PrepareReviewProxy::class)]
final readonly class PrepareReviewProxyHandler
{
    public function __construct(
        private EgressProxyImage $image,
        private LoggerInterface $logger,
    ) {
    }

    // Logged and not thrown, because the next review that asks to start queues the build again, so Messenger's own retries would only build twice.
    public function __invoke(): void
    {
        try {
            $this->image->ready();
        } catch (DockerEngineFailed $failure) {
            $this->logger->warning('Reviews wait for the egress proxy image of this release: {reason}', ['reason' => $failure->getMessage(), 'exception' => $failure]);
        }
    }
}
