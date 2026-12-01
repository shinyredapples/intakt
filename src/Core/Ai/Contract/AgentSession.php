<?php

declare(strict_types=1);

namespace Intakt\Core\Ai\Contract;

use Closure;

// A step's conversation with a subscription CLI, so a step cut off by an outage continues in the same conversation; the id is stored through the step's own recorder, because the CLI's client only learns it while the call starts.
final readonly class AgentSession
{
    // A call option, because the platform passes options through to the CLI's client; every other platform drops it.
    public const string OPTION = 'intakt_agent_session';

    // The only prompt of a resume, because the session already holds the first prompt and its instructions; the CLI is pointed at the stored id, never at its newest session (--continue, --last) or a copy (--fork-session), because those can pick another job's session on a shared account. It asks for the files again, because an approval counts only with a read the resumed call itself shows, and the reads of the cut-off call were never seen.
    public const string CONTINUE = 'Your previous run of this task was cut off before its final answer. Read the files your answer relies on again through the review tools, then give your final answer.';

    /**
     * @param Closure(string, ?string): void $recorder
     */
    private function __construct(
        public ?string $resumedId,
        // An account key, stored with the id, because only that account's CLI home holds the session.
        public ?string $account,
        private Closure $recorder,
    ) {
    }

    /**
     * @param Closure(string, ?string): void $recorder
     */
    public static function startedInto(Closure $recorder): self
    {
        return new self(null, null, $recorder);
    }

    /**
     * @param Closure(string, ?string): void $recorder
     */
    public static function resuming(string $id, string $account, Closure $recorder): self
    {
        return new self($id, $account, $recorder);
    }

    public function resumes(): bool
    {
        return null !== $this->resumedId;
    }

    public function record(string $id): void
    {
        ($this->recorder)($id, $this->account);
    }

    // A new conversation starts a session of its own, because the stopped one belongs to a conversation the retry no longer continues.
    public function anew(): self
    {
        return new self(null, null, $this->recorder);
    }

    // The account a call goes to: a resume stays a resume only there, because another account's CLI keeps its sessions in another home and would answer that it has none, which would count as a lost session; anywhere else the call starts a new session, so a switch of provider or account costs no retry.
    public function on(Account $account): self
    {
        $key = $account->key();

        return $this->resumes() && $this->account !== $key ? new self(null, $key, $this->recorder) : new self($this->resumedId, $key, $this->recorder);
    }

    // The account that holds a resumed session first, because only its CLI home has the session, and a ranking by room alone could send the resume elsewhere, where the review would start over.
    /**
     * @param array<string, mixed> $options
     * @param list<Account>        $accounts
     *
     * @return list<Account>
     */
    public static function holderFirst(array $options, array $accounts): array
    {
        $session = $options[self::OPTION] ?? null;

        if (!$session instanceof self || !$session->resumes()) {
            return $accounts;
        }

        $holder = array_filter($accounts, static fn (Account $account): bool => $account->key() === $session->account);

        return [...$holder, ...array_diff_key($accounts, $holder)];
    }
}
