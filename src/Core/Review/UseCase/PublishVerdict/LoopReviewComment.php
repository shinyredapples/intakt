<?php

declare(strict_types=1);

namespace Intakt\Core\Review\UseCase\PublishVerdict;

use Intakt\Core\Platform\Contract\Redaction;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\DroppedFinding;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Domain\OwnerFindings;
use Intakt\Plugin\Forge\Contract\CommitId;
use UnexpectedValueException;

// The shape of the loop's own reviewer comments, because the loop reads Intakt's verdict as it reads its own reviewers' (issue #1251, D1).
final readonly class LoopReviewComment
{
    private const string HEADING = '**Review by Intakt** (head %s)';
    private const string FOLLOW_UPS = 'Follow-ups:';
    private const int SHORT_HEAD = 12;
    private const string COMMENT_OPENER = '<!--';
    private const string OPEN_P2S_HEADING = '**Open P2 findings** (head %s)';
    private const string NO_VERDICT = 'No reviewer could give a verdict on this head, so Intakt could not review it.';
    private const string ALL_DROPPED = 'Intakt dropped every finding the reviewers reported on this head, so this round has no verdict. The dropped findings, each with its reason:';
    private const string WITHOUT_A_VERDICT = 'Reviewers without a verdict:';
    private const string OPEN_P2S_INTRO = 'The Code reviewers approved this head on a split vote: one of them asked for changes with only these P2 findings, so they are still open.';

    /**
     * @param list<Finding> $findings
     * @param list<Finding> $openP2s
     */
    public function __construct(
        private CommitId $head,
        private Decision $decision,
        private array $findings,
        private string $summary,
        // The P2 entries of the merged act list (one per place and cause) that the judge step recorded as left open by a split approval, so only those are named, never another approval's act items, and an entry that merged a P2 with a P3 shows the P2's id and text.
        private array $openP2s = [],
        /** @var list<OwnVerdict> */
        private array $reviewers = [],
    ) {
    }

    // Shared with the hand-overs at the review cycle limit and past the review size limit, so the loop finds Intakt's answer for a head by one heading.
    public static function headingOf(CommitId $head): string
    {
        return sprintf(self::HEADING, substr($head->hash, 0, self::SHORT_HEAD));
    }

    // Through ChangeDecision::published(), so the status follows the verdict the round budget counted.
    public function verdict(): Decision
    {
        return new ChangeDecision()->published($this->decision, $this->findings);
    }

    public function text(): string
    {
        $verdict = $this->verdict();
        $lines = [self::headingOf($this->head), ''];
        if ([] !== $this->findings) {
            // Filed as follow-ups under an approval, because the loop reads a P2 above that line as changes.
            $listed = array_map(self::lineOf(...), $this->findings);
            $lines = [...$lines, ...(Decision::Approve === $verdict ? [self::FOLLOW_UPS, ...$listed] : $listed), ''];
        }

        $json = json_encode(['verdict' => $verdict->value, 'head' => $this->head->hash, 'summary' => $this->summary, 'findings' => array_map($this->routingOf(...), $this->findings), 'reviewers' => array_map($this->entryOf(...), $this->reviewers)], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        return implode("\n", [...$lines, '```json', $json, '```']);
    }

    // Null unless the published verdict approves with recorded open P2s, so the pull request text changes only for a split approval; each line protected as the comment's own lines are.
    public function openP2Section(): ?string
    {
        $open = $this->openP2s;
        if (Decision::Approve !== $this->verdict() || [] === $open) {
            return null;
        }

        $listed = array_map(static fn (Finding $finding): string => '- '.self::lineOf($finding), $open);

        return implode("\n", [sprintf(self::OPEN_P2S_HEADING, substr($this->head->hash, 0, self::SHORT_HEAD)), '', self::OPEN_P2S_INTRO, '', ...$listed]);
    }

    // From every published entry, not only from a request for changes, because a split approval can leave an owner P2 open under its success.
    public function ownerFindings(): OwnerFindings
    {
        $open = array_any($this->findings, static fn (Finding $finding): bool => $finding->waitsOnTheOwner());

        return $open ? OwnerFindings::Open : OwnerFindings::None;
    }

    // Under the same heading, so the loop finds Intakt's answer for the head, but with no verdict block, so it reads no outcome from it (issue #5192); each reason protected as a finding line is, because a stored reason can hold a model's text.
    /**
     * @param list<string> $reasons
     */
    public static function blockedTextOf(CommitId $head, array $reasons): string
    {
        return implode("\n", [self::headingOf($head), '', self::NO_VERDICT, ...([] === $reasons ? [] : ['', ...self::listed($reasons)])]);
    }

    // Also without a verdict block, because a dropped finding asks for nothing; the reviewers did answer, so the comment names what they found instead of saying that none could give a verdict (issue #6274). Each reason on a line of its own, so a redaction that runs to the end of the finding's text leaves it.
    /**
     * @param list<DroppedFinding> $dropped
     * @param list<string>         $reasons
     */
    public static function allDroppedTextOf(CommitId $head, array $dropped, array $reasons): string
    {
        $findings = array_merge([], ...array_map(static fn (DroppedFinding $finding): array => ['- '.self::lineOf($finding), '  - Dropped: '.self::protectedLine($finding->reason)], $dropped));

        return implode("\n", [self::headingOf($head), '', self::ALL_DROPPED, '', ...$findings, ...([] === $reasons ? [] : ['', self::WITHOUT_A_VERDICT, '', ...self::listed($reasons)])]);
    }

    // Shared with the follow-up task of a merge at the round budget, so a finding is protected the same way wherever Intakt posts it. On one line, because a line break in a model's text could open a fence or a finding line of its own; the line redacted whole and alone, because a header can start in the place and end in the text, and a redaction that runs to the end of its text must end with its line, not take the verdict block with it.
    public static function lineOf(Finding|DroppedFinding $finding): string
    {
        return new Redaction()->redact(sprintf('[%s] %s: %s', $finding->severity->value, self::oneLine(self::placeOf($finding)), self::oneLine($finding->text)))
            |> self::withoutCommentOpener(...);
    }

    // Shared with the task of a rejecting catch-up review, because each text of a model there needs the protection a finding line has.
    public static function protectedLine(string $text): string
    {
        return new Redaction()->redact(self::oneLine($text)) |> self::withoutCommentOpener(...);
    }

    /**
     * @param list<string> $reasons
     *
     * @return list<string>
     */
    private static function listed(array $reasons): array
    {
        return array_map(static fn (string $reason): string => '- '.self::protectedLine($reason), $reasons);
    }

    private static function placeOf(Finding|DroppedFinding $finding): string
    {
        if (null === $finding->file) {
            return '(no file)';
        }

        return null === $finding->line ? $finding->file : $finding->file.':'.$finding->line;
    }

    // Unicode line ends too, because a reader may split on them as it splits on a newline.
    private static function oneLine(string $text): string
    {
        $line = preg_replace('/[\s\x{85}\x{2028}\x{2029}]+/u', ' ', $text) ?? throw new UnexpectedValueException('A finding holds text that is not valid UTF-8.');

        return trim($line);
    }

    // Broken after the redaction, so nothing can open it again: GitHub hides everything after an opener, the verdict block too, and a quoted marker must not reach the App's comment.
    private static function withoutCommentOpener(string $line): string
    {
        return str_replace(self::COMMENT_OPENER, '&lt;!--', $line);
    }

    // Each finding's routing in the block, because only the calling loop knows whether the owner already approved the head, so it must tell an owner-only changes verdict from one a rework can settle (issue #4872). The id is a model's text as the finding lines are, so it is protected as they are.
    /**
     * @return array{id: string, severity: string, fixable_by: string}
     */
    private function routingOf(Finding $finding): array
    {
        $id = self::protectedLine($finding->id);

        return ['id' => $id, 'severity' => $finding->severity->value, 'fixable_by' => $finding->fixable_by->value];
    }

    // Each value redacted as the finding ids are, value by value, because a redaction of the whole block could run past a value's closing quote and break the JSON the loop reads.
    /**
     * @return array{lane: string, tier: string, verdict: string, highest: ?string}
     */
    private function entryOf(OwnVerdict $reviewer): array
    {
        $redaction = new Redaction();

        return [
            'lane' => $redaction->redact($reviewer->lane->value),
            'tier' => $redaction->redact($reviewer->tier->value),
            'verdict' => $redaction->redact($reviewer->verdict->value),
            'highest' => $reviewer->highest instanceof Severity ? $redaction->redact($reviewer->highest->value) : null,
        ];
    }
}
