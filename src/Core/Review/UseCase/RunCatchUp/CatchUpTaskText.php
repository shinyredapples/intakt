<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\RunCatchUp;

use DateTimeImmutable;
use Intakt\Core\Review\Contract\CatchUpDue;
use Intakt\Core\Review\Contract\CatchUpEnded;
use Intakt\Core\Review\Contract\ChangeAddress;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FollowUpNote;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\UseCase\FileBudgetFollowUp\BudgetFollowUpText;
use Intakt\Core\Review\UseCase\PublishVerdict\LoopReviewComment;
use Intakt\Plugin\WorkSource\Contract\FollowUpTask;

// Intakt's own words hold no instruction and the whole review stays in an external block, because it is model output that read code anyone can steer (docs/design/05-architecture/07-reviews.md, the catch-up review).
final readonly class CatchUpTaskText
{
    private const int SHORT_COMMIT = 12;

    // The moment of this filing and not the landing's, because a catch-up can wait for days, the forge searches a limited number of issues since that moment, and it keeps the moment of the first try for a retry.
    public static function of(CatchUpDue $due, CatchUpEnded $rejection, DateTimeImmutable $now): FollowUpTask
    {
        $review = self::reviewOf($rejection);

        return new FollowUpTask(
            sprintf('Follow-up of %s: changes its catch-up review asked for', ChangeAddress::shortName($due->change)),
            self::body($due, $review),
            implode("\n", $review),
            self::keyOf($due),
            $now,
        );
    }

    /**
     * @return list<string>
     */
    private static function reviewOf(CatchUpEnded $rejection): array
    {
        return [
            ...array_merge([], ...array_map(self::linesOf(...), $rejection->findings)),
            ...array_map(static fn (FollowUpNote $note): string => '- Follow-up: '.LoopReviewComment::protectedLine($note->text), $rejection->followUps),
        ];
    }

    // Every field the reviewer filled in, because the change has merged and the reader of the task has no other copy of the review; not `repeat`, because a catch-up reviewer is given no earlier findings.
    /**
     * @return list<string>
     */
    private static function linesOf(Finding $finding): array
    {
        $details = array_filter([
            'Id' => $finding->id,
            'Title' => $finding->title,
            'Symbol' => $finding->symbol,
            'Kind' => $finding->kind?->value,
            'Risks' => implode(', ', array_map(static fn (FindingTag $tag): string => $tag->value, $finding->tags)),
            'Requirement' => $finding->requirement,
            'Searched for' => self::searchOf($finding->search_target),
            'Fixable by' => $finding->fixable_by->value,
            'Regression' => $finding->regression ? 'yes' : null,
            'Gap in a gate that passed' => $finding->gate_gap ? 'yes' : null,
            'Probe' => $finding->evidence?->probe,
            'Probe output' => $finding->evidence?->output,
        ], static fn (?string $detail): bool => null !== $detail && '' !== trim($detail));

        return [
            '- '.LoopReviewComment::lineOf($finding),
            ...array_map(static fn (string $name, string $detail): string => '  - '.$name.': '.LoopReviewComment::protectedLine($detail), array_keys($details), array_values($details)),
        ];
    }

    // With its kind, because a name, a file and a test can be spelled the same.
    private static function searchOf(?SearchTarget $target): ?string
    {
        return $target instanceof SearchTarget ? sprintf('%s %s', $target->kind->value, $target->value) : null;
    }

    /**
     * @param list<string> $review
     */
    private static function body(CatchUpDue $due, array $review): string
    {
        return implode("\n", [
            sprintf('The catch-up review of merged pull request %s by the reviewer `%s` asked for changes. This is its review of the merged commit `%s`:', ChangeAddress::shortName($due->change), $due->role, substr($due->landed, 0, self::SHORT_COMMIT)),
            '',
            '<!-- external -->',
            ...BudgetFollowUpText::fitted($review),
            '<!-- /external -->',
            '',
            'This is the only task filed for this review. It carries no label, so nothing is built from it until a person with write access labels it.',
        ]);
    }

    // The catch-up and not its run, because one catch-up gets one task however many of its runs there were.
    private static function keyOf(CatchUpDue $due): string
    {
        return json_encode(['catch-up', $due->round, $due->reviewer], JSON_THROW_ON_ERROR);
    }
}
