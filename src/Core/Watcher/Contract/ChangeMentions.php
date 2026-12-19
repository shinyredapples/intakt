<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeAddress;

// The texts that find the lines of some changes, so a watcher read loads those changes' lines and not a whole kind, which grows with every pull request the install ever saw (#5270). A pull request is found by its number in both spellings of a slash, because writers differ in escaping it and the repository's letter case may differ too; any other address by its project, because the caller compares addresses without letter case and a database's LIKE may not. Every text finds a superset, so the caller still checks each line it reads.
final readonly class ChangeMentions
{
    public static function of(string $project, string ...$changes): Mentions
    {
        $texts = [];

        foreach ($changes as $change) {
            $number = ChangeAddress::pullRequestNumber($change);

            if (null === $number) {
                $texts[] = '"project":'.json_encode($project, JSON_THROW_ON_ERROR);

                continue;
            }

            $texts[] = '/pull/'.$number;
            $texts[] = '\/pull\/'.$number;
        }

        return new Mentions(...array_values(array_unique($texts)));
    }
}
