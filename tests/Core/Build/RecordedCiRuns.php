<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\CiRun;
use Intakt\Plugin\Forge\Contract\CiRunOrigin;
use Intakt\Plugin\Forge\Contract\CiRunState;
use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use LogicException;
use Override;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Serves recorded CI runs per head, because the local git forge runs no CI, so the evidence of intakt:build:rework needs no GitHub; GitHubWatchReads serves an installed instance.
/**
 * @phpstan-type Run array{name: string, change: ?string, state: string, created_at: string}
 */
final readonly class RecordedCiRuns implements HeadChecks
{
    public function __construct(
        #[Autowire('%env(REWORK_RECORDING)%')]
        private string $recording,
    ) {
    }

    #[Override]
    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $runs = array_map(
            static fn (array $run): CiRun => new CiRun(null === $run['change'] ? new CiRunOrigin($run['name'], 'push', null) : new CiRunOrigin($run['name'], 'pull_request', new ChangeId($run['change'])), CiRunState::from($run['state']), self::momentOf($run['created_at'])),
            $this->read()[$head->hash] ?? [],
        );

        return new CiState($head, $runs);
    }

    private static function momentOf(string $recorded): DateTimeImmutable
    {
        $moment = DateTimeImmutable::createFromFormat(DateTimeInterface::ATOM, $recorded, new DateTimeZone('UTC'));

        return false === $moment ? throw new LogicException(sprintf('The recorded run moment "%s" is not an ATOM moment.', $recorded)) : $moment;
    }

    /**
     * @return array<string, list<Run>>
     */
    private function read(): array
    {
        $file = is_file($this->recording) ? $this->recording : throw new LogicException('REWORK_RECORDING names no recording file.');

        /** @var array<string, list<Run>> $recorded */
        $recorded = json_decode((string) file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);

        return $recorded;
    }
}
