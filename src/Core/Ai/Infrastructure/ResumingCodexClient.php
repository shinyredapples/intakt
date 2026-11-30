<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Symfony\AI\Platform\Bridge\Codex\ModelClient;
use Symfony\AI\Platform\Bridge\Codex\RawProcessResult;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Process\Process;

// Started here and not by the bridge, which always ends its command with the prompt, while the CLI resumes through a subcommand: codex exec --json <options> resume <id> <prompt>. The bridge still builds the options, so a resume runs with the same flags as the first run.
final readonly class ResumingCodexClient
{
    /**
     * @param array<string, string> $environment
     */
    public function __construct(
        private ModelClient $bridge,
        private string $sessionId,
        private string $home,
        private array $environment,
        private float $timeout,
    ) {
    }

    /**
     * @param array<string, mixed> $options
     */
    public function start(Model $model, string $prompt, array $options): RawResultInterface
    {
        $command = $this->bridge->buildCommand($prompt, [...$options, 'model' => $options['model'] ?? $model->getName()]);
        $asked = (string) array_pop($command);
        $process = new Process([...$command, 'resume', $this->sessionId, $asked], $this->home, $this->environment, null, $this->timeout);
        $process->start();

        return new RawProcessResult($process);
    }
}
