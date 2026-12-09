<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\Infrastructure;

use Intakt\Core\Review\Contract\FindingIds;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\VerdictStepDoneFinding;
use Intakt\Core\Review\Infrastructure\StoredVerdictStepDoneFindingNormalizer;
use Intakt\Tests\Support\StoredSerializerFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Serializer\Encoder\JsonEncoder;

#[CoversClass(StoredVerdictStepDoneFindingNormalizer::class)]
#[UsesClass(VerdictStepDoneFinding::class)]
#[UsesClass(FindingIds::class)]
#[UsesClass(StoredSerializerFactory::class)]
final class StoredVerdictStepDoneFindingNormalizerTest extends TestCase
{
    public function testAJudgeDoneRowStoredWithTheOldJudgeNoteKeyLoadsWithItsNote(): void
    {
        self::assertSame('Not reachable.', $this->read(',"judge_note":"Not reachable."')->verdictNote);
    }

    public function testAJudgeDoneRowStoredWithTheNewVerdictNoteKeyLoadsWithItsNote(): void
    {
        self::assertSame('Covered by F2.', $this->read(',"verdict_note":"Covered by F2."')->verdictNote);
    }

    public function testAJudgeDoneRowHoldingBothNoteKeysLoadsWithTheNewOne(): void
    {
        self::assertSame('Covered by F2.', $this->read(',"judge_note":"Not reachable.","verdict_note":"Covered by F2."')->verdictNote);
    }

    public function testAJudgeDoneRowWithoutANoteLoadsWithNone(): void
    {
        self::assertNull($this->read('')->verdictNote);
    }

    public function testAJudgeDoneRowStoredWithTheOldKeyIsWrittenAgainWithTheNewKeyOnly(): void
    {
        $written = StoredSerializerFactory::create()->serialize($this->read(',"judge_note":"Not reachable."'), JsonEncoder::FORMAT);

        self::assertStringContainsString('"verdict_note":"Not reachable."', $written);
        self::assertStringNotContainsString('judge_note', $written);
    }

    public function testANewJudgeDoneFindingIsStoredWithTheVerdictNoteKey(): void
    {
        $finding = new VerdictStepDoneFinding('F1', Severity::P1, 'Broken.', new FindingIds(), 'src/A.php', 7, 'Not reachable.');

        $written = StoredSerializerFactory::create()->serialize($finding, JsonEncoder::FORMAT);

        self::assertStringContainsString('"verdict_note":"Not reachable."', $written);
        self::assertStringNotContainsString('judge_note', $written);
    }

    private function read(string $note): VerdictStepDoneFinding
    {
        return StoredSerializerFactory::create()->deserialize('{"id":"F1","severity":"P1","text":"Broken."'.$note.'}', VerdictStepDoneFinding::class, JsonEncoder::FORMAT);
    }
}
