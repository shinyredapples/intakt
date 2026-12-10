<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Contract;

use Intakt\Core\Review\Contract\Fence;
use Intakt\Core\Review\Contract\FencedText;
use Intakt\Core\Review\Contract\PromptCut;
use Intakt\Core\Review\Contract\UntrustedSource;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PromptCut::class)]
#[UsesClass(Fence::class)]
#[UsesClass(FencedText::class)]
#[UsesClass(UntrustedSource::class)]
final class PromptCutTest extends TestCase
{
    public function testATextUnderTheCeilingPassesUnchangedWithNoNote(): void
    {
        $text = str_repeat('a', PromptCut::CEILING_BYTES);

        $fenced = $this->cut()->fenced(UntrustedSource::Diff, $text)->rendered();

        self::assertStringContainsString("\n".$text."\n<<<END ", $fenced);
        self::assertStringNotContainsString('Intakt cut', $fenced);
    }

    public function testATextAtTheCeilingIsNotCut(): void
    {
        self::assertFalse($this->cut()->cuts(str_repeat('a', PromptCut::CEILING_BYTES)));
    }

    public function testATextOneByteOverTheCeilingIsCut(): void
    {
        self::assertTrue($this->cut()->cuts(str_repeat('a', PromptCut::CEILING_BYTES + 1)));
    }

    public function testATextOverTheCeilingIsCutAndTheNoteNamesTheBytesLeftOut(): void
    {
        $text = str_repeat('q', PromptCut::CEILING_BYTES + 500);

        $fenced = $this->cut()->fenced(UntrustedSource::Diff, $text)->rendered();

        self::assertSame(PromptCut::CEILING_BYTES, substr_count($fenced, 'q'));
        self::assertStringContainsString(sprintf('%d of %d bytes are shown', PromptCut::CEILING_BYTES, PromptCut::CEILING_BYTES + 500), $fenced);
    }

    public function testTheNoteComesAfterTheClosingMarkerOfTheFence(): void
    {
        $fenced = $this->cut()->fenced(UntrustedSource::Task, str_repeat('a', PromptCut::CEILING_BYTES + 1))->rendered();

        self::assertMatchesRegularExpression('/<<<END fence-[0-9a-f]{16}>>>\n\nIntakt cut this text/', $fenced);
    }

    public function testACutTextIsTheFenceOfItsHeadWithTheCutNoteOutsideIt(): void
    {
        $text = str_repeat('a', PromptCut::CEILING_BYTES + 1);

        $fenced = $this->cut()->fenced(UntrustedSource::Task, $text);

        self::assertEquals(new Fence()->wrap(UntrustedSource::Task, str_repeat('a', PromptCut::CEILING_BYTES))->cut(PromptCut::CEILING_BYTES, PromptCut::CEILING_BYTES + 1), $fenced);
    }

    public function testATextUnderTheCeilingIsJustItsFence(): void
    {
        self::assertEquals(new Fence()->wrap(UntrustedSource::Task, 'Add a cart.'), $this->cut()->fenced(UntrustedSource::Task, 'Add a cart.'));
    }

    public function testACutNeverSplitsAMultibyteCharacter(): void
    {
        $text = str_repeat('é', PromptCut::CEILING_BYTES);

        $fenced = $this->cut()->fenced(UntrustedSource::Diff, $text)->rendered();

        self::assertTrue(mb_check_encoding($fenced, 'UTF-8'));
        self::assertSame(PromptCut::CEILING_BYTES / 2, mb_substr_count($fenced, 'é'));
    }

    public function testTheRestOfACutTextIsEveryByteAfterTheCutPointAlsoWithinAMultibyteText(): void
    {
        $text = 'a'.str_repeat('é', PromptCut::CEILING_BYTES);

        $rest = $this->cut()->rest($text);

        self::assertSame($text, mb_strcut($text, 0, PromptCut::CEILING_BYTES, 'UTF-8').$rest);
        // One byte short of the ceiling, because the next character would end past it.
        self::assertSame(PromptCut::CEILING_BYTES - 1, strlen($text) - strlen($rest));
        self::assertTrue(mb_check_encoding($rest, 'UTF-8'));
    }

    public function testATextAtTheCeilingHasNoRest(): void
    {
        self::assertSame('', $this->cut()->rest(str_repeat('a', PromptCut::CEILING_BYTES)));
    }

    public function testACutTextWithItsRestInAFileNamesThatFileAfterTheClosingMarker(): void
    {
        $fenced = $this->cut()->fencedWithRestIn(UntrustedSource::Diff, str_repeat('a', PromptCut::CEILING_BYTES + 7), '/input/checkout/rest.txt')->rendered();

        self::assertMatchesRegularExpression('/<<<END fence-[0-9a-f]{16}>>>\n\nIntakt cut this text: 100000 of 100007 bytes are shown\. The rest of this text is in the file \/input\/checkout\/rest\.txt, fenced like this text and outside the change: read that whole file in one read/', $fenced);
    }

    // Claude Code's Read shows 2000 lines when no limit is given, so a rest of many short lines needs the limit the note gives (#4796).
    public function testTheNoteAsksForAReadWithALimitOfEveryLineOfARestLongerThanTheReadToolsDefaultWindow(): void
    {
        $text = str_repeat('a', PromptCut::CEILING_BYTES).str_repeat("+\n", 5_000);

        $fenced = $this->cut()->fencedWithRestIn(UntrustedSource::Diff, $text, '/input/checkout/rest.txt')->rendered();

        // The opening marker, the rest's 5000 lines, the empty line after its last line feed and the closing marker.
        self::assertSame(5_003, count(explode("\n", $this->cut()->fencedRestOf(UntrustedSource::Diff, $text))));
        self::assertStringContainsString('read that whole file in one read, without an offset and with a limit of 5003, the number of lines it has,', $fenced);
    }

    public function testTheFileOfARestIsTheRestInAFenceOfItsOwn(): void
    {
        $text = str_repeat('a', PromptCut::CEILING_BYTES)."+b\n+c";

        self::assertSame(new Fence()->wrap(UntrustedSource::Diff, "+b\n+c")->rendered(), $this->cut()->fencedRestOf(UntrustedSource::Diff, $text));
    }

    public function testATextAtTheCeilingHasNoFileOfItsRest(): void
    {
        self::assertSame('', $this->cut()->fencedRestOf(UntrustedSource::Diff, str_repeat('a', PromptCut::CEILING_BYTES)));
    }

    public function testATextUnderTheCeilingWithARestFileIsJustItsFence(): void
    {
        self::assertEquals(new Fence()->wrap(UntrustedSource::Diff, 'diff'), $this->cut()->fencedWithRestIn(UntrustedSource::Diff, 'diff', '/input/checkout/rest.txt'));
    }

    private function cut(): PromptCut
    {
        return new PromptCut(new Fence());
    }
}
