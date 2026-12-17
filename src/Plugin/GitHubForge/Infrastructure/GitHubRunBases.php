<?php

declare(strict_types=1);

namespace Intakt\Plugin\GitHubForge\Infrastructure;

use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// The base the run's own entry for the pull request names, not the pull request's base now, because main may have moved on since the run merged the head into it.
final readonly class GitHubRunBases
{
    /**
     * @param array<mixed> $run
     *
     * @throws ChangeNotFound
     * @throws ForgeReadFailed
     */
    public function baseOf(RepositoryAddress $repository, ChangeId $change, array $run): string
    {
        $address = PullRequestAddress::of($change);
        if (!$address->isIn($repository)) {
            throw ChangeNotFound::named($change);
        }

        $entry = $this->onlyEntryOf($run, $address->number);
        $head = $entry['head'] ?? null;
        $base = $entry['base'] ?? null;
        // The entry must name the run's own head, so a base listed for another head of the pull request is never paired with this one.
        if (!is_array($head) || !is_array($base) || strtolower($this->text($head, 'sha')) !== strtolower($this->text($run, 'head_sha'))) {
            throw new ForgeReadFailed(sprintf('GitHub listed a run of pull request %d whose entry names no head and base of its own.', $address->number));
        }

        return $this->text($base, 'sha');
    }

    /**
     * @param array<mixed> $run
     *
     * @return array<mixed>
     *
     * @throws ForgeReadFailed
     */
    private function onlyEntryOf(array $run, int $number): array
    {
        $pulls = $run['pull_requests'] ?? null;
        $entries = is_array($pulls) ? array_values(array_filter($pulls, static fn (mixed $pull): bool => is_array($pull) && $number === ($pull['number'] ?? null))) : [];
        $entry = 1 === count($entries) ? $entries[0] : null;

        return is_array($entry) ? $entry : throw new ForgeReadFailed(sprintf('GitHub listed a run without one entry for pull request %d.', $number));
    }

    /**
     * @param array<mixed> $entry
     *
     * @throws ForgeReadFailed
     */
    private function text(array $entry, string $key): string
    {
        $value = $entry[$key] ?? null;

        return is_string($value) && '' !== $value ? $value : throw new ForgeReadFailed(sprintf('GitHub answered without "%s".', $key));
    }
}
