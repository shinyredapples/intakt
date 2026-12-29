<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Build\Domain;

use Intakt\Core\Build\Domain\BuildRemainder;
use Intakt\Core\Build\Domain\RemainderRefused;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

#[CoversClass(BuildRemainder::class)]
#[CoversClass(RemainderRefused::class)]
final class BuildRemainderTest extends TestCase
{
    public function testARemainderWithATitleAndABodyIsAcceptedTrimmed(): void
    {
        $remainder = BuildRemainder::fromHandedBack('{"title":" Add the export ","body":"Build it.\n\nDone when it lists every row.\n"}');

        self::assertSame(['Add the export', "Build it.\n\nDone when it lists every row."], [$remainder->title, $remainder->body]);
    }

    #[TestWith(['not json'])]
    #[TestWith(['["title","body"]'])]
    #[TestWith(['"text"'])]
    #[TestWith(['{"title":"a","body":"b","x":{"a":{"a":{"a":{"a":{"a":{"a":{"a":1}}}}}}}}'])]
    public function testATextThatIsNoJsonObjectIsRefused(string $text): void
    {
        $this->expectExceptionObject(RemainderRefused::notJson());

        BuildRemainder::fromHandedBack($text);
    }

    #[TestWith(['{"body":"b"}', 'title'])]
    #[TestWith(['{"title":"  ","body":"b"}', 'title'])]
    #[TestWith(['{"title":7,"body":"b"}', 'title'])]
    #[TestWith(['{"title":"a"}', 'body'])]
    #[TestWith(['{"title":"a","body":["b"]}', 'body'])]
    public function testAMissingOrEmptyFieldIsRefusedByName(string $text, string $field): void
    {
        $this->expectExceptionObject(RemainderRefused::emptyField($field));

        BuildRemainder::fromHandedBack($text);
    }

    #[TestWith(['\n'])]
    #[TestWith(['\r'])]
    #[TestWith(['\r\n'])]
    #[TestWith(['\u000b'])]
    #[TestWith(['\f'])]
    #[TestWith(['\u0085'])]
    #[TestWith([' '])]
    #[TestWith([' '])]
    public function testATitleOnTwoLinesIsRefusedWhateverBreaksTheLine(string $break): void
    {
        $this->expectExceptionObject(RemainderRefused::titleNotOneLine());

        BuildRemainder::fromHandedBack('{"title":"a'.$break.'b","body":"c"}');
    }

    public function testATitleWithLettersBeyondAsciiAndABodyWithUnicodeLineBreaksAreAccepted(): void
    {
        $remainder = BuildRemainder::fromHandedBack('{"title":"Añadir … à la liste 一覧","body":"a b"}');

        self::assertSame(['Añadir … à la liste 一覧', "a\u{2028}b"], [$remainder->title, $remainder->body]);
    }

    public function testAFieldAtItsLimitIsAcceptedAndOneByteOverItIsRefused(): void
    {
        $accepted = BuildRemainder::fromHandedBack(json_encode(['title' => str_repeat('t', BuildRemainder::MAX_TITLE_BYTES), 'body' => str_repeat('b', BuildRemainder::MAX_BODY_BYTES)], JSON_THROW_ON_ERROR));

        self::assertSame(BuildRemainder::MAX_BODY_BYTES, strlen($accepted->body));

        $this->expectExceptionObject(RemainderRefused::tooLong('body', BuildRemainder::MAX_BODY_BYTES));

        BuildRemainder::fromHandedBack(json_encode(['title' => 'a', 'body' => str_repeat('b', BuildRemainder::MAX_BODY_BYTES + 1)], JSON_THROW_ON_ERROR));
    }

    public function testATitleOneByteOverItsLimitIsRefused(): void
    {
        $this->expectExceptionObject(RemainderRefused::tooLong('title', BuildRemainder::MAX_TITLE_BYTES));

        BuildRemainder::fromHandedBack(json_encode(['title' => str_repeat('t', BuildRemainder::MAX_TITLE_BYTES + 1), 'body' => 'b'], JSON_THROW_ON_ERROR));
    }

    public function testAFileOverTheTotalLimitIsRefusedBeforeItIsRead(): void
    {
        $this->expectExceptionObject(RemainderRefused::tooLong('file', 16384));

        BuildRemainder::fromHandedBack(str_repeat(' ', 16385));
    }
}
