<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

// Apart from the ledger read, because which rows form the latest run is a rule of its own; BuildTaskRuns holds it, so the replay here and the state kept as each row is stored place every row alike.
final readonly class LatestBuildRun
{
    /**
     * @param list<array{?string, ?array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}}> $rows
     *
     * @return list<array{project: string, task: string, step: string, outcome: string, failure: ?string, ended_at: string, run: ?string, final: bool}>
     */
    public static function of(array $rows): array
    {
        [$runs, $started] = [new BuildTaskRuns(), []];

        foreach ($rows as $row) {
            [$run] = $row;
            if (null === $run || isset($started[$run])) {
                $runs = $runs->continuedBy($row);

                continue;
            }

            $started[$run] = true;
            $runs = $runs->startedBy($row);
        }

        return $runs->steps;
    }
}
