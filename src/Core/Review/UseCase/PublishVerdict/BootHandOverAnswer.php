<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\PublishBootHandOver;
use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\Forge\Contract\HeadStatus;
use Intakt\Plugin\Forge\Contract\PublishedVerdict;
use Intakt\Plugin\Forge\Contract\ReviewToken;
use UnexpectedValueException;

// The reason holds text the head's own code can word, so it stands only in the comment, quoted, and never in the status or in Intakt's own sentences: docs/design/05-architecture/14-threat-model.md
final readonly class BootHandOverAnswer
{
    // Fixed wording without a negation, as the size hand-over's, because a calling loop matches it.
    private const string DESCRIPTION = 'This head failed to boot; handed over to the Maintainer';
    private const string WHY = 'No review starts on this head. Why its boot failed:';
    private const string WHY_NOT_SHOWN = 'No review starts on this head. The reason is left out here; `intakt:lanes:handed-over` lists it.';
    private const string NEXT = 'Push a new commit to try again.';
    // Cut at this length because GitHub refuses a comment past 65536 characters; the two reasons of a retried head (about 4000 bytes each) still fit whole.
    private const int LONGEST_REASON = 10_000;

    public function of(PublishBootHandOver $command, string $reason): PublishedVerdict
    {
        $shown = $this->shown($reason);

        return '' === $shown ? $this->withoutReason($command) : $this->saying($command, self::WHY."\n\n".$this->quoted($shown));
    }

    // For a reason the secret scan refuses, because the head must not wait in silence for the sake of its log.
    public function withoutReason(PublishBootHandOver $command): PublishedVerdict
    {
        return $this->saying($command, self::WHY_NOT_SHOWN);
    }

    // Redacted again although the line was redacted when it was written, because an older release may have written it with fewer rules; after the invisible characters are gone, because one inside a token would hide it.
    private function shown(string $reason): string
    {
        $lines = $this->replaced('/\R/u', "\n", $reason);
        $readable = $this->replaced('/[^\P{C}\n\t]/u', '', $lines);

        return trim($this->shortened(new Redaction()->redact($readable)));
    }

    private function replaced(string $pattern, string $by, string $text): string
    {
        return preg_replace($pattern, $by, $text) ?? throw new UnexpectedValueException('The reason of a failed boot is not valid UTF-8.');
    }

    // From the middle, because the start names the step that failed and the end what it said last.
    private function shortened(string $reason): string
    {
        $cut = mb_strlen($reason) - self::LONGEST_REASON;
        $half = intdiv(self::LONGEST_REASON, 2);

        return $cut <= 0 ? $reason : mb_substr($reason, 0, $half).sprintf("\n[%d characters left out]\n", $cut).mb_substr($reason, -$half);
    }

    // A code block, so no mention, link or issue reference in it works. Each line behind a bar and without a backtick or a comment opener, because the calling loop reads this App's comments as text and must find no verdict block, finding line or marker the head wrote.
    private function quoted(string $reason): string
    {
        $inert = str_replace(['`', '<!--'], ["'", '< !--'], $reason);

        return "```text\n| ".str_replace("\n", "\n| ", $inert)."\n```";
    }

    // Without repeating its status, so a redelivery writes only what the head does not show yet; only while the change stands at the head, so a push between the hand-back and the post publishes nothing.
    private function saying(PublishBootHandOver $command, string $why): PublishedVerdict
    {
        $head = new CommitId($command->head);
        $comment = implode("\n\n", [LoopReviewComment::headingOf($head).' '.self::DESCRIPTION, $why, self::NEXT]);

        return new PublishedVerdict($head, HeadStatus::Error, self::DESCRIPTION, $comment, $this->tokenOf($command))->withoutRepeatingItsStatus()->onlyWhileCurrent();
    }

    // Encoded as a list, so no two heads share a token; a name of its own, so no other hand-over's comment on the head is taken for this one.
    private function tokenOf(PublishBootHandOver $command): ReviewToken
    {
        return new ReviewToken('boot-hand-over-'.hash('sha256', json_encode([$command->project, $command->change, $command->head], JSON_THROW_ON_ERROR)));
    }
}
