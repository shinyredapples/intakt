<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\AgentSessionNotFound;
use Override;
use Symfony\AI\Platform\Exception\RuntimeException;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Process\Process;
use Throwable;

// Read from the CLI's error output and never from its answer, because only the CLI writes there, so an agent's text cannot claim its session is gone; only on a resume, because only a resume names a stored id.
final readonly class ResumedRun implements RawResultInterface
{
    public function __construct(
        private RawResultInterface $inner,
        private string $notFound,
    ) {
    }

    #[Override]
    public function getData(): array
    {
        try {
            return $this->inner->getData();
        } catch (RuntimeException $failed) {
            throw $this->goneOr($failed);
        }
    }

    #[Override]
    public function getDataStream(): iterable
    {
        try {
            yield from $this->inner->getDataStream();
        } catch (RuntimeException $failed) {
            throw $this->goneOr($failed);
        }
    }

    #[Override]
    public function getObject(): object
    {
        return $this->inner->getObject();
    }

    private function goneOr(RuntimeException $failed): Throwable
    {
        $process = $this->inner->getObject();

        return $process instanceof Process && str_contains($process->getErrorOutput(), $this->notFound) ? AgentSessionNotFound::onResume() : $failed;
    }
}
