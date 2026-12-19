<?php

declare(strict_types=1);

namespace Intakt\Core\Watcher\Contract;

use Intakt\Core\Ledger\Contract\Mentions;
use Intakt\Core\Review\Contract\ChangeAddress;

// The one rule for the texts that find a change's ledger lines, so a watcher read loads those lines and not a whole kind, which grows with every pull request the install ever saw (#5270). Every text finds a superset, so the caller still checks each line it reads.
final readonly class ChangeMentions
{
    // Both, because writers differ: most encode a payload with escaped slashes, some with JSON_UNESCAPED_SLASHES.
    private const array SLASHES = ['\/', '/'];

    // What ChangeAddress's pull request path lets follow the number inside a stored address: the end of the JSON text, a trailing slash, a query, a fragment, or the white space canonical() trims, written as a space or as a JSON escape. A text ends with one of them, so pull request 7 never reads the lines of 70 or 700.
    private const array AFTER_NUMBER = ['"', '/', '\\', '?', '#', ' '];

    // A pull request by its number, because its owner and repository may differ in letter case and a database's LIKE may tell cases apart; any other address by its project, for the same reason, because the callers compare it without letter case.
    public static function of(string $project, string ...$changes): Mentions
    {
        $texts = [];

        foreach ($changes as $change) {
            $number = ChangeAddress::pullRequestNumber($change);
            array_push($texts, ...(null === $number ? self::projectTexts($project) : self::numberTexts($number)));
        }

        return new Mentions(...array_values(array_unique($texts)));
    }

    /**
     * @return list<string>
     */
    private static function numberTexts(string $number): array
    {
        $texts = [];

        foreach (self::SLASHES as $slash) {
            foreach (self::AFTER_NUMBER as $after) {
                $texts[] = $slash.'pull'.$slash.$number.$after;
            }
        }

        return $texts;
    }

    /**
     * @return list<string>
     */
    private static function projectTexts(string $project): array
    {
        return [
            '"project":'.json_encode($project, JSON_THROW_ON_ERROR),
            '"project":'.json_encode($project, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES),
        ];
    }
}
