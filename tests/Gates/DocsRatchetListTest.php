<?php

declare(strict_types=1);

namespace Intakt\Tests\Gates;

use Intakt\Gates\DocsRatchetLayout;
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
        self::assertSame(DocsRatchetLayout::Split, $list->layout);
        self::assertSame('#7', $list->cleanup);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', $this->hash()));
        self::assertSame(1600, $list->pageCeiling('docs/user/b.md'));
        self::assertSame('ratchet/docs/docs/a.md.json', $list->fileOf('docs/a.md'));
        self::assertSame('ratchet/docs/cleanup.json', $list->cleanupFile());
    }

    public function testASplitTreeWithoutItsCleanupFileIsMalformedAndNeverReadsTheLegacyFile(): void
    {
        $list = DocsRatchetList::fromFiles([
            'ratchet/docs/docs/a.md.json' => '{"pages": 1600}',
            'ratchet/docs.json' => '{"cleanup": "#1", "paragraphs": {}, "pages": {}}',
        ]);

        self::assertNull($list);
    }

    public function testASplitTreeIgnoresALeftoverLegacyFile(): void
    {
        $list = DocsRatchetList::fromFiles([
            'ratchet/docs/cleanup.json' => '{"cleanup": "#7"}',
            'ratchet/docs/docs/a.md.json' => '{"pages": 1600}',
            'ratchet/docs.json' => '{"cleanup": "#1", "paragraphs": {}, "pages": {"docs/b.md": 1700}}',
        ]);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame('#7', $list->cleanup);
        self::assertSame(['docs/a.md' => 1600], $list->pages);
    }

    public function testACleanupFileAloneIsAnEmptySplitList(): void
    {
        $list = DocsRatchetList::fromFiles(['ratchet/docs/cleanup.json' => '{"cleanup": "#1"}']);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame([], $list->paragraphs);
    }

    public function testATreeWithoutSplitFilesReadsTheLegacyFileWithTheSameEntries(): void
    {
        $list = DocsRatchetList::fromFiles(['ratchet/docs.json' => '{"cleanup": "#1", "paragraphs": {"docs/a.md": {"'.$this->hash().'": 90}}, "pages": {"docs/user/b.md": 1600}}']);

        self::assertInstanceOf(DocsRatchetList::class, $list);
        self::assertSame(DocsRatchetLayout::Legacy, $list->layout);
        self::assertSame(90, $list->paragraphCeiling('docs/a.md', $this->hash()));
        self::assertSame(1600, $list->pageCeiling('docs/user/b.md'));
        self::assertSame('ratchet/docs.json', $list->fileOf('docs/a.md'));
        self::assertSame('ratchet/docs.json', $list->cleanupFile());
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
