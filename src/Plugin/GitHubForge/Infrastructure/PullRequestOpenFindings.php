<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsSection;
use Intakt\Plugin\GitHubForge\Domain\RefusedCredentials;
use JsonException;
use SensitiveParameter;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Read right before the write with nothing in between, under the caller's verdict lock, so the section lands in the text as it is now; GitHub has no conditional update of a pull request's text, so an edit made between that one read and the write can still be lost (accepted, docs/design/05-architecture/14-threat-model.md). Body only, never the title.
final readonly class PullRequestOpenFindings
{
    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private StoredOpenFindingsWrites $writes,
    ) {
    }

    // A verdict without open findings leaves the pull request text as it is, so a section a person kept is never removed. Read again after the write: a push since leaves the text alone, because the section names the head it belongs to; on the same head a text without the section was overwritten from an older copy, so the publication fails and its retry writes the section again from a fresh read.
    public function write(PullRequestAddress $address, PublishedVerdict $verdict): void
    {
        if (null === $verdict->openFindings) {
            return;
        }

        // The section alone, because the text around it is a person's and stays as they wrote it.
        $own = new OpenFindingsSection($address->otherProjectLinks()->unlinked($verdict->openFindings));
        $authorized = $this->authorized();
        $path = $address->pullRequestPath();
        $found = $this->pullAt($path, $authorized);
        $written = $own->bodyFor($found, $verdict->head);
        if (null === $written) {
            return;
        }

        // Recorded before the write, because the watcher can read the new text the moment GitHub stores it, and a write GitHub stored but answered with an error must be known as Intakt's own too; the caller's verdict lock keeps the watcher from counting the record until the publication has ended. Read again after the record, because the database can wait for a lock and an edit made meanwhile would be lost.
        $earlier = $this->writes->of($verdict->token);
        $this->writes->record($verdict->token, OpenFindingsSection::bodyOf($found), $written);
        $sent = false;

        try {
            if ($this->hasChanged($found, $this->pullAt($path, $authorized))) {
                throw new ForgeWriteFailed('The pull request changed right before Intakt wrote the open findings; a retry reads it again.');
            }

            $sent = true;
            $this->call('PATCH', $path, [...$authorized, 'json' => ['body' => $written]]);
        } catch (ForgeWriteFailed|ForgeRateLimited $failure) {
            // Taken back only when GitHub cannot have stored the text, because the record would then pass a person's copy of the section off as Intakt's.
            if (!$sent || $this->isRefusal($failure)) {
                $this->writes->putBack($verdict->token, $earlier);
            }

            throw $failure;
        }

        if (null !== $own->bodyFor($this->pullAt($path, $authorized), $verdict->head)) {
            throw new ForgeWriteFailed('The pull request text lost the open findings right after Intakt wrote them; a retry writes them again.');
        }
    }

    // With the token taken once, before the read, so no token refresh falls between the read and the write and widens the window.
    /**
     * @return array<string, mixed>
     */
    private function authorized(): array
    {
        return ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_retries' => 0];
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeWriteFailed('No GitHub write of the open findings before the installation is confirmed: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    /**
     * @param array<string, mixed> $authorized
     *
     * @return array<mixed>
     */
    private function pullAt(string $path, #[SensitiveParameter] array $authorized): array
    {
        return $this->pullIn($this->call('GET', $path, $authorized));
    }

    /**
     * @param array<mixed> $found
     * @param array<mixed> $latest
     */
    private function hasChanged(array $found, array $latest): bool
    {
        return OpenFindingsSection::bodyOf($latest) !== OpenFindingsSection::bodyOf($found) || OpenFindingsSection::headOf($latest) !== OpenFindingsSection::headOf($found);
    }

    // Never retried, because a retry of a write GitHub stored but answered with an error could undo a person's edit made in between. The options are sensitive, because they hold the bearer token and a failed call's trace keeps its arguments.
    /**
     * @param array<string, mixed> $options
     */
    private function call(string $method, string $path, #[SensitiveParameter] array $options): string
    {
        try {
            $response = $this->calls->asInstallation($method, $path, $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        // The status as the code, because only a 4xx says that GitHub stored nothing.
        if ($status < 200 || $status >= 300) {
            throw new ForgeWriteFailed(sprintf('GitHub answered %d to the open findings of a pull request.', $status), $status, previous: RefusedCredentials::STATUS === $status ? new ForgeCredentialsRefused() : null);
        }

        return $body;
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeWriteFailed
    {
        return new ForgeWriteFailed(sprintf('GitHub could not be reached to write the open findings (%s).', $failure));
    }

    /**
     * @return array<mixed>
     */
    private function pullIn(string $body): array
    {
        try {
            $pull = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeWriteFailed('GitHub answered the pull request with something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        return is_array($pull) ? $pull : throw new ForgeWriteFailed('GitHub answered the pull request with JSON that is not an object.');
    }

    // A dropped connection or a 5xx is none, because GitHub may have stored the text before it failed.
    private function isRefusal(ForgeWriteFailed|ForgeRateLimited $failure): bool
    {
        return $failure instanceof ForgeRateLimited || ($failure->getCode() >= 400 && $failure->getCode() < 500);
    }
}
