<?php

declare(strict_types=1);

namespace Intakt\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Checkout;
use Intakt\Core\Review\Contract\CheckoutNotADirectory;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\SearchTarget;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\QuotesInChange;
use Intakt\Core\Review\Domain\ReviewRound;

// Tells a finding about an unchanged line: one that quotes code of a file the change does not touch. One place for the rule, because the verdict step judges such a finding and the wait for a substitute must not take it as a certain rejection.
final readonly class UntouchedFileQuotes
{
    public function __construct(private DiffPaths $paths)
    {
    }

    // Only the file the finding names, because a name found anywhere in the head would keep almost any invented quote. Not for a touched file, because a local edit there is act (docs/design/05-architecture/07-reviews.md). A P1 or P2 loses its sure place on the act list by this, so it is not about an unchanged line while it quotes the change beyond that file, such as code the change adds without a test; a P3 has no such place to lose, and a common name it shares with the change must not hide that the line is unchanged.
    public function holds(Finding $finding, ReviewRound $round, string $change): bool
    {
        $quotes = new QuotesInChange();

        if (null === $finding->file || $finding->search_target instanceof SearchTarget || [] === $quotes->countedQuotes($finding->text) || in_array($finding->file, $this->paths->in($round->diff()), true)) {
            return false;
        }

        $named = $this->headContentOf($round, $finding->file);

        return null !== $named
            && null === $quotes->reasonToDrop($finding, $named)
            && (Severity::P3 === $finding->severity || !$quotes->quotesTheChangeBeyond($finding, $change, $named));
    }

    // Null when the head holds no regular file at exactly that path, read with the bounds of the declaration check, because the path comes from the reviewer's text and a link's target is another file.
    private function headContentOf(ReviewRound $round, string $path): ?string
    {
        try {
            return CheckedOutFile::contentBehindNoLinkOf(new Checkout($round->checkoutRoot()), $path);
        } catch (CheckoutNotADirectory) {
            return null;
        }
    }
}
