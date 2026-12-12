<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Watcher\UseCase\WatchPullRequests;

use Intakt\Plugin\Forge\Contract\CiState;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\Forge\Contract\HeadChecks;
use Intakt\Tests\Core\Watcher\UseCase\AdmitHeads\RecordedChecks;
use LogicException;

// The lane's reads of the same recordings and forge pause, counted apart, so a test still counts the watcher's own reads; a head without a recording fails like an unreadable forge answer does.
final class LaneReadsOfRecordedChecks implements HeadChecks
{
    /** @var list<string> */
    public array $asked = [];

    public function __construct(private readonly RecordedChecks $checks)
    {
    }

    public function ciStateOf(string $project, CommitId $head): CiState
    {
        $before = count($this->checks->asked);

        try {
            return $this->checks->ciStateOf($project, $head);
        } catch (LogicException $missing) {
            throw new ForgeReadFailed($missing->getMessage(), 0, $missing);
        } finally {
            $this->asked = [...$this->asked, ...array_slice($this->checks->asked, $before)];
            $this->checks->asked = array_slice($this->checks->asked, 0, $before);
        }
    }
}
