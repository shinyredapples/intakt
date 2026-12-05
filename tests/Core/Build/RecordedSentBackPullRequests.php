<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Intakt\Plugin\Forge\Contract\ChangeAuthorship;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Plugin\Forge\Contract\OpenChange;
use Intakt\Plugin\Forge\Contract\OpenChangeListing;
use Intakt\Plugin\Forge\Contract\OpenChanges;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Serves recorded pull requests under GitHub's addresses, with their author and the CI runs of their heads, so the evidence of intakt:build:rework needs no GitHub; GitHubWatchReads and GitHubChangeAuthorship serve an installed instance.
/**
 * @phpstan-type Run array{name: string, state: string, created_at: string}
 * @phpstan-type Pull array{number: int, head: string, created_by_intakt: bool, runs: list<Run>}
 */
final readonly class RecordedSentBackPullRequests implements OpenChanges, ChangeAuthorship, HeadChecks
{
    public function __construct(
        #[Autowire('%env(REWORK_RECORDING)%')]
        private string $recording,
    ) {
    }

    #[Override]
    public function listOpen(string $project, ?string $validator): OpenChangeListing
    {
        $open = array_map(fn (array $pull): OpenChange => new OpenChange($this->addressOf($pull), new CommitId($pull['head']), new DateTimeImmutable('2026-12-01T10:00:00Z')), $this->read()['pulls']);

        return OpenChangeListing::listed($open, null);
    }

    #[Override]
    public function isCreatedByIntakt(ChangeId $change): bool
    {
        $pull = array_find($this->read()['pulls'], fn (array $pull): bool => $this->addressOf($pull)->value === $change->value);

        return true === ($pull['created_by_intakt'] ?? false);
    }

    #[Override]
    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $runs = [];

        foreach ($this->read()['pulls'] as $pull) {
            if ($pull['head'] === $head->hash) {
                $runs = [...$runs, ...array_map(static fn (array $run): CiRun => new CiRun(new CiRunOrigin($run['name'], 'pull_request', null), CiRunState::from($run['state']), self::momentOf($run['created_at'])), $pull['runs'])];
            }
        }

        return new CiState($head, $runs);
    }

    private static function momentOf(string $recorded): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $recorded, new DateTimeZone('UTC'));

        return false === $moment ? throw new LogicException(sprintf('The recorded run moment "%s" is not an ATOM moment.', $recorded)) : $moment;
    }

    /**
     * @param Pull $pull
     */
    private function addressOf(array $pull): ChangeId
    {
        return new ChangeId(sprintf('https://github.com/%s/pull/%d', $this->read()['repository'], $pull['number']));
    }

    /**
     * @return array{repository: string, pulls: list<Pull>}
     */
    private function read(): array
    {
        $file = is_file($this->recording) ? $this->recording : throw new LogicException('REWORK_RECORDING names no recording file.');

        /** @var array{repository: string, pulls: list<Pull>} $recorded */
        $recorded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return $recorded;
    }
}
