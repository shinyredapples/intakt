<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\ReviewerForLoop\Infrastructure;

use DateTimeImmutable;
use Intakt\Core\Ledger\Contract\Ledger;
use Intakt\Core\Ledger\Contract\LedgerPayloads;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerBuildTokens;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerCallTokens;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerMergeCycles;
use Intakt\Core\ReviewerForLoop\Infrastructure\LedgerMergedTasks;
use Intakt\Core\ReviewerForLoop\Infrastructure\RecordedMoment;
use Intakt\Plugin\Forge\Contract\BranchChangeState;
use Intakt\Plugin\Forge\Contract\ChangeId;
use Intakt\Plugin\Forge\Contract\ChangeNotFound;
use Intakt\Plugin\Forge\Contract\PullRequestStates;
use Intakt\Tests\Support\StoredSerializerFactory;
use LogicException;
use Override;

// The recorded forge. Holds null for a pull request that is not merged, because one it does not hold at all must answer as not found.
final readonly class RecordedMerges implements PullRequestStates
{
    /**
     * @param array<string, ?string> $merges
     */
    public function __construct(private array $merges = [])
    {
    }

    #[Override]
    public function stateOf(string $project, ChangeId $change): BranchChangeState
    {
        return $this->mergedAt($project, $change) instanceof DateTimeImmutable ? BranchChangeState::Merged : BranchChangeState::Open;
    }

    #[Override]
    public function mergedAt(string $project, ChangeId $change): ?DateTimeImmutable
    {
        if (!array_key_exists($change->value, $this->merges)) {
            throw ChangeNotFound::named($change);
        }

        $moment = $this->merges[$change->value];

        return null === $moment ? null : RecordedMoment::parse($moment) ?? throw new LogicException(sprintf('The recorded merge moment "%s" is no moment.', $moment));
    }

    public function over(Ledger $ledger): LedgerMergedTasks
    {
        return new LedgerMergedTasks($ledger, $this, new LedgerMergeCycles($ledger), new LedgerBuildTokens($ledger), new LedgerCallTokens($ledger, new LedgerPayloads(StoredSerializerFactory::create())));
    }
}
