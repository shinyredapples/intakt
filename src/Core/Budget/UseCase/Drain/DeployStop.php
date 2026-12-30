<?php

declare(strict_types=1);

namespace Intakt\Core\Budget\UseCase\Drain;

use Symfony\Component\DependencyInjection\Attribute\Exclude;

// Catches Ctrl-C, SIGTERM and the SIGHUP of a closed terminal while a deploy waits for running builds, so the wait can end with its drain lifted. Not Symfony's SignalableCommandInterface, because that subscribes a command for its whole run, and a stop during the deploy's command must end this process as it always does.
#[Exclude]
final class DeployStop
{
    private const array SIGNALS = [SIGINT, SIGTERM, SIGHUP];

    private bool $asked = false;

    /**
     * @var array<int, callable|int>
     */
    private array $earlier = [];

    private bool $dispatchedAtOnceEarlier = false;

    public function listen(): void
    {
        $this->dispatchedAtOnceEarlier = pcntl_async_signals(true);

        foreach (self::SIGNALS as $signal) {
            $this->earlier[$signal] = pcntl_signal_get_handler($signal);
            pcntl_signal($signal, function (): void {
                $this->asked = true;
            });
        }
    }

    public function giveBack(): void
    {
        foreach ($this->earlier as $signal => $handler) {
            pcntl_signal($signal, $handler);
        }

        // Last, because the mode holds for the whole process and its other handlers too.
        pcntl_async_signals($this->dispatchedAtOnceEarlier);
    }

    public function isAsked(): bool
    {
        return $this->asked;
    }
}
