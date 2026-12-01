<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Contract\InstallationDoesNotMatchConfiguration;
use Intakt\Plugin\GitHubForge\Contract\InstallationNotReadBack;
use Intakt\Plugin\GitHubForge\Contract\InstallationTokenNotMinted;
use Intakt\Plugin\GitHubForge\Contract\MilestoneItem;
use Intakt\Plugin\GitHubForge\Contract\MilestoneReads;
use Intakt\Plugin\GitHubForge\Contract\OpenMilestone;
use JsonException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface;

// Each milestone's own items are read by its number, because two milestones may share a due date and only the number tells them apart.
final readonly class GitHubMilestones implements MilestoneReads
{
    private const int PAGE_SIZE = 100;
    private const int MAX_PAGES = 10;
    private const int UNAUTHORIZED = 401;

    public function __construct(
        private GitHubCalls $calls,
        private CheckedInstallationTokens $tokens,
        private WatchedRepositories $repositories,
        private GitHubMoments $moments,
    ) {
    }

    public function openOf(string $project): array
    {
        $repository = $this->repositories->addressOf($project)->path();
        $milestones = $this->everyPage($repository.'/milestones', ['state' => 'open']);

        return array_map(fn (array $milestone): OpenMilestone => $this->milestoneOf($repository, $milestone), $milestones);
    }

    /**
     * @param array<string, string|int> $query
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function everyPage(string $path, array $query): array
    {
        $listed = [];
        for ($page = 1; $page <= self::MAX_PAGES; ++$page) {
            $answer = $this->page($path, [...$query, 'per_page' => self::PAGE_SIZE, 'page' => $page]);
            $listed = [...$listed, ...$answer];
            if (count($answer) < self::PAGE_SIZE) {
                return $listed;
            }
        }

        throw new ForgeReadFailed('GitHub lists more milestones or milestone items than this forge reads.');
    }

    /**
     * @param array<string, string|int> $query
     *
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function page(string $path, array $query): array
    {
        $options = ['auth_bearer' => $this->bearer(), 'query' => $query, 'headers' => ['Accept' => 'application/vnd.github+json']];

        try {
            $response = $this->calls->asInstallation('GET', $path, $options);
            $status = $response->getStatusCode();
            $body = $response->getContent(false);
        } catch (ExceptionInterface $failure) {
            throw $this->unreachable($failure::class);
        }

        if ($status < 200 || $status >= 300) {
            throw new ForgeReadFailed(sprintf('GitHub answered %d to a read of the milestones.', $status), previous: self::UNAUTHORIZED === $status ? new ForgeCredentialsRefused() : null);
        }

        return $this->listIn($body);
    }

    /**
     * @throws ForgeReadFailed
     */
    private function bearer(): string
    {
        try {
            return $this->tokens->current()->value;
        } catch (InstallationTokenNotMinted|InstallationNotReadBack|InstallationDoesNotMatchConfiguration $refused) {
            throw new ForgeReadFailed('No GitHub read of the milestones: '.$refused->getMessage(), $refused->getCode(), previous: $refused);
        }
    }

    // Not chained to the client's exception, because its trace holds the request options with the bearer token.
    private function unreachable(string $failure): ForgeReadFailed
    {
        return new ForgeReadFailed(sprintf('GitHub could not be reached (%s).', $failure));
    }

    /**
     * @return list<array<mixed>>
     *
     * @throws ForgeReadFailed
     */
    private function listIn(string $body): array
    {
        try {
            $listed = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $invalid) {
            throw new ForgeReadFailed('GitHub listed the milestones as something other than JSON.', $invalid->getCode(), previous: $invalid);
        }

        // `{}` decodes to the same empty array as `[]`, so only the answer's first character tells an empty object from an empty list.
        if (!is_array($listed) || !array_is_list($listed) || !str_starts_with(ltrim($body), '[')) {
            throw new ForgeReadFailed('GitHub answered a milestone listing that is not a list.');
        }

        return array_map(static fn (mixed $item): array => is_array($item) ? $item : throw new ForgeReadFailed('GitHub listed a milestone or an item that is not an object.'), $listed);
    }

    /**
     * @param array<mixed> $milestone
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function milestoneOf(string $repository, array $milestone): OpenMilestone
    {
        $number = $milestone['number'] ?? null;
        $title = $milestone['title'] ?? null;
        $due = $milestone['due_on'] ?? null;
        $open = $milestone['open_issues'] ?? null;
        if (!is_int($number) || $number < 1 || !is_string($title) || (null !== $due && !is_string($due)) || !is_int($open)) {
            throw new ForgeReadFailed('GitHub listed a milestone without its number, title, due date or count of open items.');
        }

        $items = 0 === $open ? [] : $this->openItemsIn($repository, $number);
        if ([] === $items && $open > 0) {
            throw new ForgeReadFailed(sprintf('GitHub counted %d open items in milestone #%d and then listed none, so whether it is empty is not known until the next read.', $open, $number));
        }

        return new OpenMilestone($number, $title, null === $due ? null : $this->moments->parse($due), $items);
    }

    /**
     * @return list<MilestoneItem>
     *
     * @throws ForgeReadFailed
     * @throws ForgeRateLimited
     */
    private function openItemsIn(string $repository, int $milestone): array
    {
        return array_map(
            static fn (array $item): MilestoneItem => is_int($item['number'] ?? null) && $item['number'] > 0 ? new MilestoneItem($item['number']) : throw new ForgeReadFailed('GitHub listed a milestone item without its number.'),
            $this->everyPage($repository.'/issues', ['milestone' => $milestone, 'state' => 'open']),
        );
    }
}
