<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\DocsRatchetList;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(DocsRatchetList::class)]
final class DocsRatchetListTest extends TestCase
{
    public function testASplitTreeLoadsEachPagesParagraphsAndPageCeiling(): void
    {
        $list = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#7"}',
            'ratchet/docs/docs/a.md.json' => '{"paragraphs": {"'.$this->hash().'": 90}}',
            'ratchet/docs/docs/user/b.md.json' => '{"pages": 1600}',
        ]);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame('#7', $list->cleanup);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', $this->hash()));
        self::assertSame(1600, $list->pageCeiling('docs/user/b.md'));
        self::assertSame('ratchet/docs/docs/a.md.json', $list->fileOf('docs/a.md'));
    }

    public function testAPageFileWithoutTheCleanupFileIsMalformed(): void
    {
        self::assertNull(DocsRatchetList::fromFiles(['ratchet/docs/docs/a.md.json' => '{"pages": 1600}']));
    }

    public function testTheFormerSharedListFileSuppliesNoList(): void
    {
        self::assertNull(DocsRatchetList::fromFiles(['ratchet/docs.json' => '{"cleanup": "#1", "paragraphs": {}, "pages": {}}']));
    }

    public function testTheListedPagesAreThoseWithParagraphsOrACeilingEachOnce(): void
    {
        $list = new DocsRatchetList('#1', ['docs/a.md' => [], 'docs/user/b.md' => [$this->hash() => 90]], ['docs/user/b.md' => 1600, 'docs/user/c.md' => 1700]);

        self::assertSame(['docs/a.md', 'docs/user/b.md', 'docs/user/c.md'], $list->listedPages());
    }

    public function testACleanupFileAloneIsAnEmptySplitList(): void
    {
        $list = DocsRatchetList::fromFiles(['ratchet/docs/cleanup.json' => '{"cleanup": "#1"}']);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame([], $list->paragraphs);
    }

    public function testATreeWithNoListFilesLoadsNothing(): void
    {
        self::assertNull(DocsRatchetList::fromFiles([]));
    }

    public function testAKeyOfOnlyDigitsIsRead(): void
    {
        $list = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#1"}',
            'ratchet/docs/docs/a.md.json' => '{"paragraphs": {"1234567890123456": 90}}',
        ]);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', '1234567890123456'));
    }

    public function testAPageFileOutsideTheFolderOrWithATraversingNameIsMalformed(): void
    {
        $cleanup = ['ratchet/docs/cleanup.json' => '{"cleanup": "#1"}'];

        self::assertNull(DocsRatchetList::fromFiles([...$cleanup, 'ratchet/docs/../a.md.json' => '{"pages": 1600}']));
        self::assertNull(DocsRatchetList::fromFiles([...$cleanup, 'ratchet/docs/.md.json' => '{"pages": 1600}']));
        self::assertNull(DocsRatchetList::fromFiles([...$cleanup, 'ratchet/docs/a.md.json' => '{"pages": 1600, "paragraphs": []}']));
    }

    public function testAPageIsListedWhenItHoldsParagraphsOrACeiling(): void
    {
        $list = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#1"}',
            'ratchet/docs/docs/a.md.json' => '{"paragraphs": {}}',
        ]);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertTrue($list->listsPage('docs/a.md'));
        self::assertFalse($list->listsPage('docs/b.md'));
    }

    private function hash(): string
    {
        return str_repeat('ab', 8);
    }
}
