<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\FindingTag;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Infrastructure\StoredFindingNormalizer;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\Exception\ExceptionInterface;
use Symfony\Component\Serializer\Normalizer\AbstractNormalizer;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;

#[CoversClass(StoredFindingNormalizer::class)]
#[UsesClass(Finding::class)]
#[UsesClass(FindingIds::class)]
#[UsesClass(StoredSerializerFactory::class)]
final class StoredFindingNormalizerTest extends TestCase
{
    public function testAFindingIsWrittenWithItsMergedIds(): void
    {
        self::assertSame(['F2'], $this->normalized([])['merged']);
    }

    public function testACallerThatNamesItsFieldsWithoutMergedGetsNoMergedIds(): void
    {
        $normalized = $this->normalized([AbstractNormalizer::ATTRIBUTES => ['id', 'text']]);

        self::assertSame(['id' => 'F1', 'text' => 'Broken.'], $normalized);
    }

    public function testACallerThatNamesMergedAmongItsFieldsGetsTheMergedIds(): void
    {
        $normalized = $this->normalized([AbstractNormalizer::ATTRIBUTES => ['id', 'merged']]);

        self::assertSame(['id' => 'F1', 'merged' => ['F2']], $normalized);
    }

    public function testACallerThatLeavesMergedOutGetsNoMergedIds(): void
    {
        $normalized = $this->normalized([AbstractNormalizer::IGNORED_ATTRIBUTES => ['merged']]);

        self::assertArrayNotHasKey('merged', $normalized);
        self::assertSame('F1', $normalized['id']);
    }

    public function testAFindingWithAJudgeNoteIsWrittenWithIt(): void
    {
        $normalized = $this->normalized([], $this->finding()->withJudgeNote('Rejected: covered by F2.'));

        self::assertSame('Rejected: covered by F2.', $normalized['verdict_note']);
    }

    public function testAFindingWithoutAJudgeNoteIsWrittenWithoutTheKey(): void
    {
        self::assertArrayNotHasKey('verdict_note', $this->normalized([]));
    }

    public function testACallerThatNamesItsFieldsWithoutJudgeNoteGetsNoJudgeNote(): void
    {
        $normalized = $this->normalized([AbstractNormalizer::ATTRIBUTES => ['id']], $this->finding()->withJudgeNote('Deferred.'));

        self::assertSame(['id' => 'F1'], $normalized);
    }

    public function testACallerThatLeavesJudgeNoteOutGetsNoJudgeNote(): void
    {
        $normalized = $this->normalized([AbstractNormalizer::IGNORED_ATTRIBUTES => ['verdict_note']], $this->finding()->withJudgeNote('Deferred.'));

        self::assertArrayNotHasKey('verdict_note', $normalized);
        self::assertSame(['F2'], $normalized['merged']);
    }

    public function testAStoredFindingWithTheOldJudgeNoteKeyLoadsWithItsNote(): void
    {
        self::assertSame('Deferred.', $this->readNotes(',"judge_note":"Deferred."')->judgeNote());
    }

    public function testAStoredFindingWithTheNewVerdictNoteKeyLoadsWithItsNote(): void
    {
        self::assertSame('Rejected.', $this->readNotes(',"verdict_note":"Rejected."')->judgeNote());
    }

    public function testAStoredFindingHoldingBothNoteKeysLoadsWithTheNewOne(): void
    {
        self::assertSame('Rejected.', $this->readNotes(',"judge_note":"Deferred.","verdict_note":"Rejected."')->judgeNote());
    }

    public function testAStoredFindingWhoseNewNoteIsNullIgnoresAnOldNote(): void
    {
        self::assertNull($this->readNotes(',"judge_note":"Deferred.","verdict_note":null')->judgeNote());
    }

    public function testANewFindingWithANoteIsStoredWithoutTheOldKey(): void
    {
        self::assertArrayNotHasKey('judge_note', $this->normalized([], $this->finding()->withJudgeNote('Deferred.')));
    }

    public function testAStoredFindingFixableByBuilderLoadsAsFixableByTheDeveloper(): void
    {
        self::assertSame(FixableBy::Developer, $this->read('builder')->fixable_by);
    }

    public function testAStoredFindingFixableByDeveloperLoadsAsFixableByTheDeveloper(): void
    {
        self::assertSame(FixableBy::Developer, $this->read('developer')->fixable_by);
    }

    public function testAStoredFindingFixableByTheOwnerStaysFixableByTheOwner(): void
    {
        self::assertSame(FixableBy::Owner, $this->read('owner')->fixable_by);
    }

    public function testAStoredBuilderRowWrittenAgainSaysDeveloper(): void
    {
        $written = StoredSerializerFactory::create()->serialize($this->read('builder'), JsonEncoder::FORMAT);

        self::assertStringContainsString('"fixable_by":"developer"', $written);
        self::assertStringNotContainsString('"fixable_by":"builder"', $written);
    }

    public function testANewFindingIsStoredWithFixableByDeveloper(): void
    {
        $new = new Finding('F1', Severity::P2, 'src/A.php', 7, null, 'Broken.', FixableBy::Developer, false, null, null);

        $written = StoredSerializerFactory::create()->serialize($new, JsonEncoder::FORMAT);

        self::assertStringContainsString('"fixable_by":"developer"', $written);
        self::assertStringNotContainsString('builder', $written);
    }

    public function testAFindingFixableByTheOwnerIsWrittenAsTheOwner(): void
    {
        self::assertStringContainsString('"fixable_by":"owner"', StoredSerializerFactory::create()->serialize($this->read('owner'), JsonEncoder::FORMAT));
    }

    public function testAStoredFindingWithAnUnknownFixableByValueIsRefused(): void
    {
        $this->expectException(ExceptionInterface::class);

        $this->read('judge');
    }

    public function testAStoredFindingWithoutTagsLoadsWithNone(): void
    {
        self::assertSame([], $this->read('developer')->tags);
    }

    public function testAFindingsTagsSurviveStorage(): void
    {
        $finding = new Finding('F1', Severity::P2, 'src/A.php', 7, null, 'Racy.', FixableBy::Developer, false, null, null, tags: [FindingTag::Concurrency, FindingTag::DataLoss]);
        $serializer = StoredSerializerFactory::create();

        $read = $serializer->deserialize($serializer->serialize($finding, JsonEncoder::FORMAT), Finding::class, JsonEncoder::FORMAT);

        self::assertSame([FindingTag::Concurrency, FindingTag::DataLoss], $read->tags);
    }

    private function read(string $fixableBy): Finding
    {
        $row = '{"id":"a","severity":"P2","file":"src/A.php","line":7,"symbol":null,"text":"Broken.","fixable_by":"'.$fixableBy.'","repeat":false,"requirement":null,"evidence":null,"regression":false}';

        return StoredSerializerFactory::create()->deserialize($row, Finding::class, JsonEncoder::FORMAT);
    }

    private function readNotes(string $notes): Finding
    {
        $row = '{"id":"a","severity":"P2","file":"src/A.php","line":7,"symbol":null,"text":"Broken.","fixable_by":"developer","repeat":false,"requirement":null,"evidence":null,"regression":false'.$notes.'}';

        return StoredSerializerFactory::create()->deserialize($row, Finding::class, JsonEncoder::FORMAT);
    }

    /**
     * @param array<string, mixed> $context
     *
     * @return array<mixed>
     */
    private function normalized(array $context, ?Finding $finding = null): array
    {
        $finding ??= $this->finding();
        $serializer = StoredSerializerFactory::create();
        self::assertInstanceOf(NormalizerInterface::class, $serializer);

        $normalized = $serializer->normalize($finding, JsonEncoder::FORMAT, $context);
        self::assertIsArray($normalized);

        return $normalized;
    }

    private function finding(): Finding
    {
        return new Finding('F1', Severity::P1, 'src/A.php', 7, null, 'Broken.', FixableBy::Developer, false, null, null, merged: new FindingIds('F2'));
    }
}
