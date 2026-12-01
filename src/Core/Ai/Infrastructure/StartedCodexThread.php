<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Infrastructure;

use Intakt\Core\Ai\Contract\AgentSession;
use Symfony\Component\Process\Exception\ProcessSignaledException;
use Symfony\Component\Process\Process;
use Symfony\Component\Uid\Uuid;

// Read from the CLI's first event, which it writes before it sends anything to the model, so the id is stored while the call has barely started.
final readonly class StartedCodexThread
{
    private const string THREAD_STARTED = 'thread.started';

    public function __construct(
        private Process $process,
    ) {
    }

    public function recordInto(AgentSession $session): void
    {
        // The output read so far first, because waitUntil() checks only on more of it, and start() may have read the event already.
        if (null === $this->reportedId()) {
            $this->process->waitUntil(fn (): bool => null !== $this->reportedId());
        }

        $id = $this->reportedId();

        // A failed CLI is left to the bridge's own failure and the account errors read from it; a turn that completed without the event fails, because its review could never be resumed.
        if (null === $id && $this->endedSuccessfully()) {
            throw CodexSessionIdUnreadable::missing();
        }

        if (null === $id) {
            return;
        }

        if (!Uuid::isValid($id)) {
            $this->process->stop(0);

            throw CodexSessionIdUnreadable::from($id);
        }

        $session->record($id);
    }

    // Matched on the event and field names of a recorded stream of the pinned CLI (tests/Fixtures/Codex/first-run.jsonl), because a guessed name would store no id and leave the step unresumable.
    /**
     * @phpstan-impure
     */
    private function reportedId(): ?string
    {
        foreach (explode(PHP_EOL, $this->process->getOutput()) as $line) {
            $event = json_decode($line, true);

            if (is_array($event) && self::THREAD_STARTED === ($event['type'] ?? null)) {
                return is_string($event['thread_id'] ?? null) ? $event['thread_id'] : '';
            }
        }

        return null;
    }

    // Waited for, because the CLI ends its output before it exits and counts as not successful until it has exited; a killed CLI is a failed one, whose signal the bridge reports when it waits itself.
    private function endedSuccessfully(): bool
    {
        try {
            return 0 === $this->process->wait();
        } catch (ProcessSignaledException) {
            return false;
        }
    }
}
