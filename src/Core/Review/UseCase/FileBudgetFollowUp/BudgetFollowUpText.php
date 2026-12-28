<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\FileBudgetFollowUp;

use Intakt\Core\Merge\Contract\ChangeLanded;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;

// Intakt's own words hold no instruction and the findings stay in an external block, because they are model output that read code anyone can steer (docs/design/05-architecture/14-threat-model.md).
final readonly class BudgetFollowUpText
{
    // Below the 65536 characters GitHub stores of a body, with room for the text around the list and the marker, because a refused create would lose every finding.
    public const int LISTED_CHARACTERS = 60_000;

    private const int SHORT_HEAD = 12;

    /**
     * @param list<Finding> $open
     */
    public static function of(ChangeLanded $landed, array $open): FollowUpTask
    {
        $name = ChangeAddress::shortName($landed->change);
        $listed = self::listed($open);

        return new FollowUpTask(
            sprintf('Follow-up of %s: findings left open at the review budget', $name),
            self::body($name, $landed->reviewedHead, $listed),
            implode("\n", $listed),
            self::keyOf($landed),
            $landed->landedAt,
        );
    }

    // Shared with the task of a rejecting catch-up review, because both must fit one issue. Each line gets an equal share when they do not, so a long finding is shortened instead of pushing another one out.
    /**
     * @param list<string> $lines
     *
     * @return list<string>
     */
    public static function fitted(array $lines): array
    {
        if (mb_strlen(implode("\n", $lines)) <= self::LISTED_CHARACTERS) {
            return $lines;
        }

        $share = intdiv(self::LISTED_CHARACTERS, count($lines)) - 2;

        return array_map(static fn (string $line): string => mb_strlen($line) <= $share ? $line : mb_substr($line, 0, $share).'…', $lines);
    }

    // The most severe first, so a reader meets what matters most; once per wording, because two reviewers can report a finding in the same words.
    /**
     * @param list<Finding> $open
     *
     * @return list<string>
     */
    private static function listed(array $open): array
    {
        usort($open, static fn (Finding $one, Finding $other): int => $one->severity->value <=> $other->severity->value);

        return array_values(array_unique(array_map(static fn (Finding $finding): string => '- '.LoopReviewComment::lineOf($finding), $open)));
    }

    /**
     * @param list<string> $listed
     */
    private static function body(string $name, string $head, array $listed): string
    {
        return implode("\n", [
            sprintf('%s landed at the end of its review budget. These findings were still open on its last reviewed head `%s`:', $name, substr($head, 0, self::SHORT_HEAD)),
            '',
            '<!-- external -->',
            ...self::fitted($listed),
            '<!-- /external -->',
            '',
            'This is the only task filed for them. It carries no label, so nothing is built from it until a person with write access labels it.',
        ]);
    }

    // The pull request in its one canonical form and the reviewed head, encoded as a list so no part can end where another begins; never the message, because a second delivery of the outcome must find the first one's task.
    private static function keyOf(ChangeLanded $landed): string
    {
        return json_encode(['review-budget', $landed->project, ChangeAddress::canonical($landed->change), $landed->reviewedHead], JSON_THROW_ON_ERROR);
    }
}
