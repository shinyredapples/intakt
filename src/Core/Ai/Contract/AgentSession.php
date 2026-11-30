<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Closure;

// A step's conversation with a subscription CLI, so a step cut off by an outage continues in the same conversation; the id is stored through the step's own recorder, because the CLI's client only learns it while the call starts.
final readonly class AgentSession
{
    // A call option, because the platform passes options through to the CLI's client; every other platform drops it.
    public const string OPTION = 'intakt_agent_session';

    // The only prompt of a resume, because the session already holds the first prompt and its instructions; the CLI is pointed at the stored id, never at its newest session (--continue, --last) or a copy (--fork-session), because those can pick another job's session on a shared account.
    public const string CONTINUE = 'Your previous run of this task was cut off before its final answer. Continue where it stopped and give your final answer.';

    /**
     * @param Closure(string): void $recorder
     */
    private function __construct(
        public ?string $resumedId,
        private Closure $recorder,
    ) {
    }

    /**
     * @param Closure(string): void $recorder
     */
    public static function startedInto(Closure $recorder): self
    {
        return new self(null, $recorder);
    }

    /**
     * @param Closure(string): void $recorder
     */
    public static function resuming(string $id, Closure $recorder): self
    {
        return new self($id, $recorder);
    }

    public function resumes(): bool
    {
        return null !== $this->resumedId;
    }

    public function record(string $id): void
    {
        ($this->recorder)($id);
    }

    // A new conversation starts a session of its own, because the stopped one belongs to a conversation the retry no longer continues.
    public function anew(): self
    {
        return new self(null, $this->recorder);
    }
}
