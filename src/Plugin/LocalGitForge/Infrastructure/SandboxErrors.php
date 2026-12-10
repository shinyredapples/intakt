<?php

declare(strict_types=1);

namespace Intakt\Plugin\LocalGitForge\Infrastructure;

use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

// A sandbox step's standard error, read chunk by chunk as it arrives: whether the ready line came, as a line of its own after whatever the setup printed before it (a mount warning), and a tail of fixed size of what followed it, or of everything when it never came, so a step that writes megabytes there cannot fill the worker's memory. One per step, never a service, because it holds that step's state.
#[Exclude]
final class SandboxErrors
{
    private const string READY_LINE = "\n".ProbeSandbox::READY."\n";

    private bool $started = false;

    // Before the ready line, the last bytes read, which a ready line split across two chunks starts in; a newline in front at first, so a ready line at the very start is found too.
    private string $unmatched = "\n";

    private string $tail = '';

    // hrtime() when the ready line arrived, so the time a step is charged starts with the step and not with the sandbox's setup.
    private ?int $readyAt = null;

    // At least one byte, because substr() with a length of -0 would keep the whole stream with no bound.
    public function __construct(private readonly int $keptBytes)
    {
        if ($keptBytes < 1) {
            throw new InvalidArgumentException(sprintf('A sandbox keeps at least one byte of its errors, not %d.', $keptBytes));
        }
    }

    public function add(string $chunk): void
    {
        if ($this->started) {
            $this->keep($chunk);

            return;
        }

        $read = $this->unmatched.$chunk;
        $at = strpos($read, self::READY_LINE);

        if (false === $at) {
            $this->keep($chunk);
            $this->unmatched = substr($read, -(strlen(self::READY_LINE) - 1));

            return;
        }

        $this->started = true;
        $this->readyAt = hrtime(true);
        $this->tail = '';
        $this->keep(substr($read, $at + strlen(self::READY_LINE)));
    }

    public function started(): bool
    {
        return $this->started;
    }

    // Zero before the ready line, because no step ran before it.
    public function secondsSinceReady(): float
    {
        return null === $this->readyAt ? 0.0 : (hrtime(true) - $this->readyAt) / 1e9;
    }

    // Once started, only what the step itself wrote, so a failed step reports neither the ready line nor the setup's lines before it.
    public function output(): string
    {
        return trim($this->tail);
    }

    private function keep(string $chunk): void
    {
        $this->tail = substr($this->tail.$chunk, -$this->keptBytes);
    }
}
