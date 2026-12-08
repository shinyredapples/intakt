<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsSection;
use Intakt\Plugin\GitHubForge\Domain\RefusedCredentials;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Read right before the write with nothing in between, under the caller's verdict lock, so the section lands in the text as it is now; GitHub has no conditional update of a pull request's text, so an edit made between that one read and the write can still be lost (accepted, docs/design/05-architecture/14-threat-model.md). Body only, never the title.
final readonly class PullRequestOpenFindings
{
    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
    ) {
    }

    // A verdict without open findings leaves the pull request text as it is, so a section a person kept is never removed.
    public function write(PullRequestAddress $address, CommitId $head, ?string $section): void
    {
        if (null === $section) {
            return;
        }

        $own = new OpenFindingsSection($section);
        $bearer = $this->bearer();
        $written = $own->bodyFor($this->pullAt($address, $bearer), $head);
        if (null === $written) {
            return;
        }

        $this->call('PATCH', $address->pullRequestPath(), $bearer, ['body' => $written]);
        $this->confirm($own, $address, $head, $bearer);
    }

    // With the token taken before the read, so no token refresh falls between the read and the write and widens the window.
    /**
     * @return array<mixed>
     */
    private function pullAt(PullRequestAddress $address, string $bearer): array
    {
        return $this->pullIn($this->call('GET', $address->pullRequestPath(), $bearer));
    }

    // Never retried, because a retry of a write GitHub stored but answered with an error could undo a person's edit made in between.
    /**
     * @param array<string, string> $payload
     */
    private function call(string $method, string $path, string $bearer, array $payload = []): string
    {
        $options = ['auth_bearer' => $bearer, 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_retries' => 0];

        try {
            $response = $this->calls->asInstallation($method, $path, [] === $payload ? $options : [...$options, 'json' => $payload]);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeWriteFailed(sprintf('GitHub answered %d to the open findings of a pull request.', $status), previous: RefusedCredentials::STATUS === $status ? new ForgeCredentialsRefused() : null);
        }

        return $body;
    }

    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeWriteFailed('No GitHub write of the open findings before the installation is confirmed: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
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

    // Read again after the write: a push since leaves the text alone, because the section names the head it belongs to; on the same head a text without the section was overwritten from an older copy, so the publication fails and its retry writes the section again from a fresh read.
    private function confirm(OpenFindingsSection $own, PullRequestAddress $address, CommitId $head, string $bearer): void
    {
        if (null !== $own->bodyFor($this->pullAt($address, $bearer), $head)) {
            throw new ForgeWriteFailed('The pull request text lost the open findings right after Intakt wrote them; a retry writes them again.');
        }
    }
}
