<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Override;
use Symfony\AI\Platform\Bridge\Codex\ModelClient;
use Symfony\AI\Platform\Bridge\Codex\RawProcessResult;
use Symfony\AI\Platform\Model;
use Symfony\AI\Platform\ModelClientInterface;
use Symfony\AI\Platform\Result\RawResultInterface;
use Symfony\Component\Process\Process;

// Started here and not by the bridge, which always ends its command with the prompt, while the CLI resumes through a subcommand: codex exec --json <options> resume <id> <prompt>. The bridge still builds the options, so a resume runs with the same flags as the first run.
final readonly class ResumingCodexClient implements ModelClientInterface
{
    private const string PROMPT = 'prompt';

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

    #[Override]
    public function supports(Model $model): bool
    {
        return $this->bridge->supports($model);
    }

    #[Override]
    public function request(Model $model, array|string $payload, array $options = []): RawResultInterface
    {
        $command = $this->bridge->buildCommand($this->promptOf($payload), [...$options, 'model' => $options['model'] ?? $model->getName()]);
        $prompt = (string) array_pop($command);
        $process = new Process([...$command, 'resume', $this->sessionId, $prompt], $this->home, $this->environment, null, $this->timeout);
        $process->start();

        return new RawProcessResult($process);
    }

    /**
     * @param array<string|int, mixed>|string $payload
     */
    private function promptOf(array|string $payload): string
    {
        if (is_string($payload)) {
            return $payload;
        }

        $prompt = $payload[self::PROMPT] ?? '';

        return is_string($prompt) ? $prompt : '';
    }
}
