<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeWriteFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

// One home for adding and removing a label, because the status label and an outvoted steering label are written the same way.
final readonly class GitHubLabelWrites
{
    private const int NOT_FOUND = 404;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
    ) {
    }

    /**
     * @throws ForgeWriteFailed
     */
    public function add(string $issuePath, string $label): void
    {
        $this->write('POST', $issuePath.'/labels', ['labels' => [$label]]);
    }

    // Checked against the labels GitHub answers, because a 2xx alone does not show the object holds the label afterwards, and a mark the caller reports as made must be on the object.
    /**
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    public function addShown(string $issuePath, string $label): void
    {
        $answer = $this->write('POST', $issuePath.'/labels', ['labels' => [$label]]);

        if (!in_array($label, $this->namesIn($answer), true)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered the write of the %s label without that label.', $label));
        }
    }

    /**
     * @throws ForgeWriteFailed
     */
    public function remove(string $issuePath, string $label): bool
    {
        return self::NOT_FOUND !== $this->write('DELETE', $issuePath.'/labels/'.rawurlencode($label), [])->getStatusCode();
    }

    /**
     * @param array<string, mixed> $body
     *
     * @throws ForgeWriteFailed
     * @throws ForgeRateLimited
     */
    private function write(string $method, string $path, array $body): ResponseInterface
    {
        $options = ['auth_bearer' => $this->bearer(), 'headers' => ['Accept' => 'application/vnd.github+json'], 'max_retries' => 0];
        if ([] !== $body) {
            $options['json'] = $body;
        }

        try {
            $response = $this->calls->asInstallation($method, $path, $options);
            $status = $response->getStatusCode();
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        // Tolerated, because a label someone removed meanwhile is the state the removal asks for.
        if (('DELETE' !== $method || self::NOT_FOUND !== $status) && ($status < 200 || $status >= 300)) {
            throw new ForgeWriteFailed(sprintf('GitHub answered %d to a write.', $status));
        }

        return $response;
    }

    // The whole answer must be GitHub's list of label records, because a name found anywhere else does not show the label is on the object.
    /**
     * @return list<string>
     *
     * @throws ForgeWriteFailed
     */
    private function namesIn(ResponseInterface $answer): array
    {
        try {
            $labels = $answer->toArray(false);
        } catch (ExceptionInterface) {
            $labels = null;
        }

        if (!is_array($labels) || !array_is_list($labels)) {
            throw $this->noLabelList();
        }

        $names = [];
        foreach ($labels as $entry) {
            $name = is_array($entry) ? $entry['name'] ?? null : null;
            if (!is_string($name)) {
                throw $this->noLabelList();
            }
            $names[] = $name;
        }

        return $names;
    }

    private function noLabelList(): ForgeWriteFailed
    {
        return new ForgeWriteFailed('GitHub answered a label write without a list of labels.');
    }

    /**
     * @throws ForgeWriteFailed
     */
    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeWriteFailed('No GitHub write of a label: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeWriteFailed
    {
        return new ForgeWriteFailed(sprintf('GitHub could not be reached for a write (%s).', $failure));
    }
}
