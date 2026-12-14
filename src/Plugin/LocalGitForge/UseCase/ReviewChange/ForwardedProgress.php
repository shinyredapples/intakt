<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\UseCase\ReviewChange;

use Intakt\Core\Review\Contract\ReviewProgress;
use Intakt\Core\Review\Contract\RoundProgress;
use Mcp\Server\ClientGateway;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Sends a step only when it moved, because MCP progress values must increase; excluded because the tool builds it per call.
#[Exclude]
final class ForwardedProgress implements ReviewProgress
{
    private int $sent = -1;

    public function __construct(private readonly ClientGateway $client)
    {
    }

    public function reached(RoundProgress $progress): void
    {
        // The judge is one more step because the round is not done when the reviewers are.
        $step = $progress->reviewersFinished + ($progress->judged ? 1 : 0);

        if ($step <= $this->sent) {
            return;
        }

        $this->sent = $step;
        $this->client->progress($step, $progress->reviewers + 1, $this->messageFor($progress));
    }

    private function messageFor(RoundProgress $progress): string
    {
        if ($progress->judged) {
            return 'The verdict step has decided the round.';
        }

        if ($progress->reviewersFinished === $progress->reviewers) {
            return 'All Code reviewers finished, their verdict step is reading their findings.';
        }

        return sprintf('%d of %d Code reviewers finished.', $progress->reviewersFinished, $progress->reviewers);
    }
}
