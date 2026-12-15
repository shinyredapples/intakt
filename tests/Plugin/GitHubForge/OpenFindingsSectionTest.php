<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Plugin\Forge\Contract\CommitId;
use Intakt\Plugin\GitHubForge\Domain\OpenFindingsSection;
use Intakt\Plugin\GitHubWorkSource\Domain\IssueReferences;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(OpenFindingsSection::class)]
#[UsesClass(CommitId::class)]
#[UsesClass(IssueReferences::class)]
final class OpenFindingsSectionTest extends TestCase
{
    private const string HEAD = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const string MARKED = "<!-- intakt-open-findings -->\nOpen P2.\n<!-- /intakt-open-findings -->";

    public function testTheSectionIsAppendedAfterThePersonsText(): void
    {
        self::assertSame("Adds the thing.\n\n".self::MARKED, $this->bodyFor("Adds the thing.\n"));
    }

    public function testAnEmptyTextGetsOnlyTheSection(): void
    {
        self::assertSame(self::MARKED, $this->section()->bodyFor(['head' => ['sha' => self::HEAD], 'body' => null], new CommitId(self::HEAD)));
    }

    public function testAnEarlierSectionIsReplacedAndTheTextAroundItKept(): void
    {
        $body = "Before.\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->\nAfter.";

        self::assertSame("Before.\n".self::MARKED."\nAfter.", $this->bodyFor($body));
    }

    public function testATextThatAlreadyHoldsTheSectionNeedsNoWrite(): void
    {
        self::assertNull($this->bodyFor("Adds the thing.\n\n".self::MARKED));
    }

    public function testAStartMarkerWithoutItsEndGetsAWholeSectionAppended(): void
    {
        self::assertSame("Quotes <!-- intakt-open-findings --> here.\n\n".self::MARKED, $this->bodyFor('Quotes <!-- intakt-open-findings --> here.'));
    }

    public function testARetryAfterAQuotedStartMarkerKeepsTheTextBeforeTheSection(): void
    {
        $quoted = "Quotes <!-- intakt-open-findings --> here.\n\nMore text.";
        $first = (string) $this->bodyFor($quoted);
        $retried = new OpenFindingsSection('Other P2.')->bodyFor(['head' => ['sha' => self::HEAD], 'body' => $first], new CommitId(self::HEAD));

        self::assertSame([$quoted."\n\n".self::MARKED, null], [$first, $this->bodyFor($first)]);
        self::assertSame($quoted."\n\n<!-- intakt-open-findings -->\nOther P2.\n<!-- /intakt-open-findings -->", $retried);
    }

    public function testAnEndMarkerQuotedInsideALineEndsNoSection(): void
    {
        $body = "<!-- intakt-open-findings -->\nOld list.\nQuotes <!-- /intakt-open-findings --> here.";

        self::assertSame($body."\n\n".self::MARKED, $this->bodyFor($body));
    }

    public function testMarkersShownInAFencedExampleAreLeftInTheExample(): void
    {
        $example = "Marker example:\n\n```markdown\n<!-- intakt-open-findings -->\nKeep this example.\n<!-- /intakt-open-findings -->\n```";

        self::assertSame($example."\n\n".self::MARKED, $this->bodyFor($example));
    }

    public function testARetryAfterAFencedExampleWritesNothing(): void
    {
        $example = "Marker example:\n\n```markdown\n<!-- intakt-open-findings -->\nKeep this example.\n<!-- /intakt-open-findings -->\n```";

        self::assertNull($this->bodyFor((string) $this->bodyFor($example)));
    }

    public function testMarkersInATildeFenceAreLeftInTheExampleAndTheSectionAfterItIsReplaced(): void
    {
        $example = "~~~~\n<!-- intakt-open-findings -->\nKeep this example.\n<!-- /intakt-open-findings -->\n```\n~~~~";

        self::assertSame($example."\n\n".self::MARKED, $this->bodyFor($example."\n\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->"));
    }

    public function testAnUnclosedBacktickFenceIsClosedBeforeTheAppendedSection(): void
    {
        $body = "Example:\n\n````php\n<!-- intakt-open-findings -->\n\$total = 1;\n<!-- /intakt-open-findings -->\n";

        self::assertSame("Example:\n\n````php\n<!-- intakt-open-findings -->\n\$total = 1;\n<!-- /intakt-open-findings -->\n````\n\n".self::MARKED, $this->bodyFor($body));
    }

    public function testAnUnclosedTildeFenceIsClosedBeforeTheAppendedSection(): void
    {
        $body = "Notes:\n~~~\nStill typing";

        self::assertSame("Notes:\n~~~\nStill typing\n~~~\n\n".self::MARKED, $this->bodyFor($body));
    }

    public function testARetryAfterClosingAnUnclosedFenceWritesNothing(): void
    {
        foreach (["Example:\n\n````php\n\$total = 1;", "Notes:\n~~~\nStill typing"] as $body) {
            self::assertNull($this->bodyFor((string) $this->bodyFor($body)));
        }
    }

    public function testAnUnclosedFenceInAListItemIsClosedAtTheOpenersIndent(): void
    {
        $first = (string) $this->bodyFor("1. Run\n\n   ```bash\n   make\n");

        self::assertSame("1. Run\n\n   ```bash\n   make\n   ```\n\n".self::MARKED, $first);
        self::assertNull($this->bodyFor($first));
    }

    public function testAnIndentedTildeFenceIsClosedByAnUnindentedCloser(): void
    {
        $body = " ~~~\n<!-- intakt-open-findings -->\n~~~\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->";

        self::assertSame(" ~~~\n<!-- intakt-open-findings -->\n~~~\n".self::MARKED, $this->bodyFor($body));
    }

    public function testAnInlineCodeSpanOfThreeBackticksOpensNoFence(): void
    {
        $body = "Run ```make``` first.\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->";

        self::assertSame("Run ```make``` first.\n".self::MARKED, $this->bodyFor($body));
    }

    public function testALoneStartMarkerBelowTheSectionLeavesTheSectionInPlace(): void
    {
        $body = "Before.\n<!-- intakt-open-findings -->\nOld list.\n<!-- /intakt-open-findings -->\n\n<!-- intakt-open-findings -->\nA person's note.";

        self::assertSame("Before.\n".self::MARKED."\n\n<!-- intakt-open-findings -->\nA person's note.", $this->bodyFor($body));
    }

    public function testAFenceLineInsideAnHtmlCommentLeavesALaterFencedExampleAlone(): void
    {
        $body = "<!--\n```\n-->\nMarker example:\n\n```\n<!-- intakt-open-findings -->\nKeep this example.\n<!-- /intakt-open-findings -->\n```";

        self::assertSame($body."\n\n".self::MARKED, $this->bodyFor($body));
        self::assertNull($this->bodyFor($body."\n\n".self::MARKED));
    }

    public function testMarkersInsideAPreBlockAreLeftInIt(): void
    {
        $body = "<pre>\n<!-- intakt-open-findings -->\nKeep this example.\n<!-- /intakt-open-findings -->\n</pre>";

        self::assertSame($body."\n\n".self::MARKED, $this->bodyFor($body));
    }

    public function testAnUnclosedHtmlCommentIsClosedBeforeTheAppendedSection(): void
    {
        $first = (string) $this->bodyFor("Notes:\n<!--\nhidden draft");

        self::assertSame("Notes:\n<!--\nhidden draft\n-->\n\n".self::MARKED, $first);
        self::assertNull($this->bodyFor($first));
    }

    public function testClosingKeywordsInTheSectionAreBrokenSoTheyCloseNothing(): void
    {
        $joiner = "\u{2060}";
        $section = new OpenFindingsSection('- [P2] a.php:1: Fixes #12, closed: #3 and resolves owner/repo#4.');
        $written = (string) $section->bodyFor(['head' => ['sha' => self::HEAD], 'body' => 'Adds the thing.'], new CommitId(self::HEAD));

        self::assertStringContainsString("Fixes{$joiner} #12, closed{$joiner}: #3 and resolves{$joiner} owner/repo#4.", $written);
        self::assertSame([], new IssueReferences()->closedBy($written));
        self::assertNull($section->bodyFor(['head' => ['sha' => self::HEAD], 'body' => $written], new CommitId(self::HEAD)));
    }

    public function testAPullRequestThatMovedPastTheJudgedHeadIsLeftAlone(): void
    {
        self::assertNull($this->section()->bodyFor(['head' => ['sha' => str_repeat('b', 40)], 'body' => 'Adds the thing.'], new CommitId(self::HEAD)));
    }

    public function testAPullRequestWithoutAHeadIsLeftAlone(): void
    {
        self::assertNull($this->section()->bodyFor(['body' => 'Adds the thing.'], new CommitId(self::HEAD)));
    }

    private function bodyFor(string $body): ?string
    {
        return $this->section()->bodyFor(['head' => ['sha' => self::HEAD], 'body' => $body], new CommitId(self::HEAD));
    }

    private function section(): OpenFindingsSection
    {
        return new OpenFindingsSection('Open P2.');
    }
}
