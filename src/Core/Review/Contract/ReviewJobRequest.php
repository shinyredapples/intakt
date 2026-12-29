<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Contract;

use Intakt\Core\Ai\Contract\AccountLogin;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Job\Contract\HeldLogin;
use Intakt\Core\Platform\Contract\HeldCredentialSpans;
use Intakt\Core\Platform\Contract\RedactedSpans;
use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Platform\Contract\Redactor;
use InvalidArgumentException;
use Override;
use SensitiveParameter;
use Symfony\Component\DependencyInjection\Attribute\Exclude;

#[Exclude]
final readonly class ReviewJobRequest implements Redactor
{
    public function __construct(
        public string $project,
        // A clone at the head with a .git folder of its own, never a worktree, because the job's script refuses any other checkout.
        public string $checkout,
        public string $head,
        // The panel reviewer's role name, so two reviewers of one head run as two jobs.
        public string $reviewer,
        public ResolvedModel $model,
        // Passed to the CLI as it is, so untrusted text in it is fenced by whoever writes it.
        #[SensitiveParameter]
        public string $prompt,
        // Null only for a run whose CLI needs none, because a job is given the login of the account it runs on and no other.
        public ?AccountLogin $login = null,
        // Set by the vendor from the time left in the reviewer's hold, because a verdict after the hold is discarded as late.
        public int $seconds = JobReview::LONGEST_SECONDS,
        // The name of the file at the checkout's root that holds the whole diff the prompt cut, so the job's script allows that one untracked file; null when the prompt cut nothing.
        public ?string $diffFile = null,
        // The review's probes, so the job gets the probe tool and Intakt answers its calls; null for a job without the tool.
        public ?JobProbes $probes = null,
    ) {
        // Refused here, because the job script hands a login to Claude Code or Codex alone, and a login of another provider would reach the wrong vendor or be ignored.
        if ($login instanceof AccountLogin && (!in_array($model->provider, [Provider::ClaudeCode, Provider::Codex], true) || $login->account->provider !== $model->provider)) {
            throw new InvalidArgumentException(sprintf('A review job takes a login only for a claude_code or codex reviewer on an account of the same provider, not the %s account %s for a %s reviewer.', $login->account->provider->value, $login->account->name, $model->provider->value));
        }
    }

    // Through the constructor, because a login refreshed after its access token expired must pass the same provider check as the first.
    public function withLogin(#[SensitiveParameter] AccountLogin $login): self
    {
        return new self($this->project, $this->checkout, $this->head, $this->reviewer, $this->model, $this->prompt, $login, $this->seconds, $this->diffFile, $this->probes);
    }

    // Only the login's value, not the other shapes of a log line, because a cut header in the answer could take the verdict with it; they are redacted where the verdict is stored.
    public function withoutLogin(#[SensitiveParameter] string $text): string
    {
        if (!$this->login instanceof AccountLogin) {
            return $text;
        }
        $spans = new HeldCredentialSpans()->in($text, ...$this->secretsOf($this->login));

        // A failed match would leave the rest unredacted, so nothing of the text goes on.
        return $spans instanceof RedactedSpans ? $spans->replacedIn($text) : Redaction::MARKER;
    }

    // In one pass over the text as it came, because a login replaced first would hide where a longer secret that starts with it ends.
    public function withoutAnySecret(#[SensitiveParameter] string $text, #[SensitiveParameter] string ...$held): string
    {
        $login = $this->login instanceof AccountLogin ? $this->secretsOf($this->login) : [];

        return new Redaction()->redact($text, ...$login, ...$held);
    }

    #[Override]
    public function redact(string $text): string
    {
        return $this->withoutLogin($text);
    }

    // From the login's secrets, the ones withoutLogin() redacts, so what a cut may hide cannot drift from what is redacted.
    #[Override]
    public function spellsEachHeldValueWithin(int $bytes): bool
    {
        return !$this->login instanceof AccountLogin || new HeldCredentialSpans()->spelledWithin($bytes, ...$this->secretsOf($this->login));
    }

    // A copy without the prompt, because a trace that holds the redactor shows the object.
    public function loginRedaction(): Redactor
    {
        return new self($this->project, $this->checkout, $this->head, $this->reviewer, $this->model, '', $this->login);
    }

    // For the job's runner, because an address the job was refused is recorded for good and may hold the login.
    public function heldLogin(): ?HeldLogin
    {
        return $this->login instanceof AccountLogin ? new HeldLogin(...$this->secretsOf($this->login)) : null;
    }

    // A Codex login is a whole auth.json, and a CLI that leaks it quotes one token of it, never the file; every value under its tokens is held, so a new token kind Codex adds is held too.
    /**
     * @return list<string>
     */
    private function secretsOf(#[SensitiveParameter] AccountLogin $login): array
    {
        $token = $login->token();
        $contents = Provider::Codex === $login->account->provider ? json_decode($token, true) : null;
        if (!is_array($contents)) {
            return [$token];
        }
        $held = is_array($contents['tokens'] ?? null) ? $contents['tokens'] : [];
        $held[] = $contents['OPENAI_API_KEY'] ?? null;

        return [$token, ...array_values(array_filter($held, is_string(...)))];
    }
}
