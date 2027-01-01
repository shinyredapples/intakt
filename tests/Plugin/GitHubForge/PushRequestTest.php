<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Intakt\Core\Git\Contract\Paths;
use Intakt\Plugin\GitHubForge\Domain\ChangeNotShown;
use Intakt\Plugin\GitHubForge\Domain\CiFinding;
use Intakt\Plugin\GitHubForge\Domain\CiScanResult;
use Intakt\Plugin\GitHubForge\Domain\HeldChange;
use Intakt\Plugin\GitHubForge\Domain\PushRequest;
use Intakt\Plugin\GitHubForge\Domain\UnchangedFloors;
use Intakt\Plugin\GitHubForge\Domain\WorkflowFinding;
use Intakt\Plugin\GitHubForge\Domain\WorkflowRisk;
use Intakt\Plugin\GitHubForge\Domain\WorkflowSide;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PushRequest::class)]
#[CoversClass(UnchangedFloors::class)]
#[UsesClass(Paths::class)]
#[UsesClass(ChangeNotShown::class)]
#[UsesClass(CiFinding::class)]
#[UsesClass(CiScanResult::class)]
#[UsesClass(HeldChange::class)]
#[UsesClass(WorkflowFinding::class)]
#[UsesClass(WorkflowRisk::class)]
#[UsesClass(WorkflowSide::class)]
final class PushRequestTest extends TestCase
{
    private const string HEAD = '0123456789abcdef0123456789abcdef01234567';
    private const string ANSWERED = '89abcdef0123456789abcdef0123456789abcdef';
    private const string DIFF = "diff --git a/bin/check b/bin/check\n--- a/bin/check\n+++ b/bin/check\n@@ -1 +1 @@\n-old\n+new\n";

    public function testTheRequestShowsTheFindingsTheCompleteDiffTheApprovalAndItsMarker(): void
    {
        $body = new PushRequest()->for(new HeldChange(self::HEAD, self::DIFF), $this->scan());

        self::assertStringContainsString("```text\nmain .github/workflows/ci.yml line 9: unreadable: the runner comes from a variable\nci bin/check\n```", $body);
        self::assertStringContainsString("```diff\n".self::DIFF.'```', $body);
        self::assertStringContainsString("\n    approve ".self::HEAD."\n", $body);
        self::assertStringEndsWith("\n<!-- intakt-push-request: ".self::HEAD.' -->', $body);
    }

    public function testADiffWithBackticksGetsALongerFenceSoItCannotCloseIt(): void
    {
        $diff = "+````\n+**forged**\n";

        $body = new PushRequest()->for(new HeldChange(self::HEAD, $diff), $this->scan());

        self::assertStringContainsString("`````diff\n".$diff.'`````', $body);
    }

    public function testARequestOfExactlyTheCommentLimitIsShown(): void
    {
        $request = new PushRequest();
        $short = mb_strlen($request->for(new HeldChange(self::HEAD, ''), $this->scan()));

        $body = $request->for(new HeldChange(self::HEAD, str_repeat('é', PushRequest::MAX_CHARACTERS - $short)), $this->scan());

        self::assertSame(PushRequest::MAX_CHARACTERS, mb_strlen($body));
    }

    public function testARequestOneCharacterOverTheLimitIsNotShownAndMustBeSplit(): void
    {
        $request = new PushRequest();
        $short = mb_strlen($request->for(new HeldChange(self::HEAD, ''), $this->scan()));

        $this->expectExceptionObject(ChangeNotShown::because(sprintf('the request with its diff is %d characters, more than one comment holds (65536), so the change must be split', PushRequest::MAX_CHARACTERS + 1)));

        (void) $request->for(new HeldChange(self::HEAD, str_repeat('x', PushRequest::MAX_CHARACTERS + 1 - $short)), $this->scan());
    }

    public function testADiffThatIsNotUtf8IsNotShown(): void
    {
        $this->expectExceptionObject(ChangeNotShown::because('the diff is not UTF-8 text, so a comment cannot show it'));

        (void) new PushRequest()->for(new HeldChange(self::HEAD, "+\xff\n"), $this->scan());
    }

    public function testADiffWithANulByteIsNotShown(): void
    {
        $this->expectExceptionObject(ChangeNotShown::because('the diff holds a NUL byte, so a comment cannot show it'));

        (void) new PushRequest()->for(new HeldChange(self::HEAD, "+a\0b\n"), $this->scan());
    }

    public function testTheUnchangedFloorFilesStandBeforeTheCompleteDiffAndNameTheAnsweredCommit(): void
    {
        $body = new PushRequest()->for($this->change(), $this->scan(), new UnchangedFloors(self::ANSWERED, new Paths('.github/ci.yml', 'gates/`rule`')));

        self::assertStringContainsString(sprintf("as in `%s`, the commit of your last answer before this request (the diff below still shows the whole change):\n\n```text\n.github/ci.yml\ngates/`rule`\n```\n\nThe complete change:\n\n```diff\n", self::ANSWERED).self::DIFF.'```', $body);
        self::assertStringEndsWith(sprintf("\n<!-- intakt-push-unchanged-since: %s -->\n<!-- intakt-push-request: %s -->", self::ANSWERED, self::HEAD), $body);
    }

    public function testAnEmptyListLeavesTheRequestAsItWasWithoutOne(): void
    {
        $request = new PushRequest();

        self::assertSame($request->for($this->change(), $this->scan()), $request->for($this->change(), $this->scan(), new UnchangedFloors(self::ANSWERED, new Paths())));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pathsThatWouldReadAsSomethingElse(): iterable
    {
        yield 'a line break' => ["gates/x\nbin/check"];
        yield 'a line separator' => ["gates/x\u{2028}bin/check"];
        yield 'a direction override' => ["gates/\u{202E}txt.sh"];
        yield 'bytes that are no UTF-8' => ["gates/caf\xe9"];
        yield 'a space at the end' => ['gates/rule '];
        yield 'a space at the start' => [' gates/rule'];
        yield 'two spaces in a row' => ['gates/a  rule'];
        yield 'a no-break space' => ["gates/a\u{A0}rule"];
        yield 'a tab' => ["gates/a\trule"];
        yield 'an accent of its own after the letter' => ["gates/cafe\u{301}"];
        yield 'a Cyrillic letter that looks Latin' => ["gates/rul\u{435}"];
    }

    public function testAFileNameWithSingleSpacesInsideIsListed(): void
    {
        self::assertSame("gates/my own rule\n~gates/x!", new UnchangedFloors(self::ANSWERED, new Paths('gates/my own rule', '~gates/x!'))->lines());
    }

    // Left out, because the list only informs and a line of it must be exactly one file that stayed.
    #[DataProvider('pathsThatWouldReadAsSomethingElse')]
    public function testAPathThatWouldReadAsAnotherIsNotListed(string $path): void
    {
        $body = new PushRequest()->for($this->change(), $this->scan(), new UnchangedFloors(self::ANSWERED, new Paths($path, 'gates/rule')));

        self::assertStringContainsString("```text\ngates/rule\n```\n\nThe complete change:", $body);
    }

    public function testAListThatFitsTheCommentExactlyIsShownAndOneThatDoesNotIsLeftOut(): void
    {
        $request = new PushRequest();
        $list = new UnchangedFloors(self::ANSWERED, new Paths('gates/rule'));
        $room = PushRequest::MAX_CHARACTERS - mb_strlen($request->for(new HeldChange(self::HEAD, ''), $this->scan(), $list));

        $fitting = $request->for(new HeldChange(self::HEAD, str_repeat('x', $room)), $this->scan(), $list);
        $over = $request->for(new HeldChange(self::HEAD, str_repeat('x', $room + 1)), $this->scan(), $list);

        self::assertSame([PushRequest::MAX_CHARACTERS, self::ANSWERED], [mb_strlen($fitting), $request->answeredNamedIn($fitting)]);
        self::assertSame($request->for(new HeldChange(self::HEAD, str_repeat('x', $room + 1)), $this->scan()), $over);
    }

    public function testABuiltRequestNamesItsCommitAndTheAnsweredCommitItsListWasReadFrom(): void
    {
        $request = new PushRequest();
        $listed = $request->for($this->change(), $this->scan(), new UnchangedFloors(self::ANSWERED, new Paths('gates/rule')));
        $plain = $request->for($this->change(), $this->scan());

        self::assertSame([self::HEAD, self::ANSWERED], [$request->commitAskedIn($listed), $request->answeredNamedIn($listed)]);
        self::assertSame([self::HEAD, null], [$request->commitAskedIn($plain), $request->answeredNamedIn($plain)]);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function textsThatAreNoRequest(): iterable
    {
        yield 'a marker without the opening' => ["Looks good.\n<!-- intakt-push-request: ".self::HEAD.' -->'];
        yield 'text after the marker' => ["**This change stays local until the owner approves its push.** x\n<!-- intakt-push-request: ".self::HEAD." -->\nmore"];
        yield 'a short id' => ["**This change stays local until the owner approves its push.** x\n<!-- intakt-push-request: 0123456 -->"];
    }

    #[DataProvider('textsThatAreNoRequest')]
    public function testATextThatIsNoRequestNamesNoCommit(string $body): void
    {
        self::assertNull(new PushRequest()->commitAskedIn($body));
    }

    private function change(): HeldChange
    {
        return new HeldChange(self::HEAD, self::DIFF);
    }

    private function scan(): CiScanResult
    {
        return new CiScanResult([new CiFinding(WorkflowSide::Main, '.github/workflows/ci.yml', new WorkflowFinding(WorkflowRisk::Unreadable, 9, 'the runner comes from a variable'))], ['bin/check']);
    }
}
