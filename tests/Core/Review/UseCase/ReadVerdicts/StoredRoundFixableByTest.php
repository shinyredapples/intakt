<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Review\UseCase\ReadVerdicts;

use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Finding;
use Intakt\Core\Review\Contract\FixableBy;
use Intakt\Core\Review\Contract\Severity;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\ChangeRound;
use Intakt\Core\Review\Domain\ReviewRound;
use Intakt\Core\Review\Domain\RoundReviewer;
use Intakt\Core\Review\Infrastructure\ReviewerAnswer\Verdict as ReviewerAnswer;
use Intakt\Core\Review\Infrastructure\StoredFindingNormalizer;
use Intakt\Core\Review\UseCase\ReadVerdicts\StoredVerdicts;
use Intakt\Tests\Core\Review\UseCase\RunReviewRound\RoundFixture;
use Intakt\Tests\Support\KernelTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\UsesClass;
use Symfony\Bridge\Doctrine\Types\UuidType;
use Symfony\Component\Serializer\Encoder\JsonEncoder;
use Symfony\Component\Serializer\SerializerInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;

#[Group('persistence')]
#[CoversClass(StoredVerdicts::class)]
#[UsesClass(ReviewRound::class)]
#[UsesClass(RoundReviewer::class)]
#[UsesClass(ChangeRound::class)]
#[UsesClass(ReviewerAnswer::class)]
#[UsesClass(StoredFindingNormalizer::class)]
final class StoredRoundFixableByTest extends KernelTestCase
{
    // Kept as main's stored serializer wrote it, because the rows an install already holds say builder until #4423 renamed the value.
    private const string VERDICT_STORED_BEFORE_THE_RENAME = '{"verdict":"changes","findings":[{"id":"a","severity":"P2","file":"src\/A.php","line":7,"symbol":null,"text":"Broken.","fixable_by":"builder","repeat":false,"requirement":null,"evidence":null,"regression":false,"gate_gap":false,"title":null,"kind":null,"merged":[]}],"resolved":[],"follow_ups":[]}';

    private RoundFixture $fixture;

    public function testARoundStoredBeforeTheRenameStillLoadsWithAFindingFixableByTheDeveloper(): void
    {
        $id = $this->storedRound(self::VERDICT_STORED_BEFORE_THE_RENAME);

        $verdict = $this->storedVerdicts()->ofReviewer($this->fixture->round($id)->reviewers()[0]);

        self::assertSame(FixableBy::Builder, $verdict?->findings[0]->fixable_by);
    }

    public function testANewRoundIsStoredWithTheDeveloperValue(): void
    {
        $verdict = new Verdict(Decision::Changes, [new Finding('a', Severity::P2, 'src/A.php', 7, null, 'Broken.', FixableBy::Builder, false, null, null)], [], []);
        $id = $this->storedRound($this->serializer()->serialize(ReviewerAnswer::fromVerdict($verdict), JsonEncoder::FORMAT));

        $row = $this->fixture->entities->getConnection()->fetchOne('SELECT verdict FROM round_reviewer WHERE round_id = ?', [Uuid::fromString($id)], [UuidType::NAME]);

        self::assertIsString($row);
        self::assertStringContainsString('"fixable_by":"developer"', $row);
    }

    protected function setUp(): void
    {
        $this->fixture = new RoundFixture(self::getContainer());
    }

    private function storedRound(string $verdictJson): string
    {
        $command = $this->fixture->commandFor('fixable-by', 1);
        $id = Uuid::v7();
        $round = new ReviewRound($id, $command->target, new ChangeRound('fixable-by', 1, null));
        $round->addReviewer(new UuidV7(UuidV7::generate($this->fixture->clock->now())), $command->panel->reviewers[0]);
        $round->reviewers()[0]->recordVerdict($verdictJson, null);

        $this->fixture->entities->persist($round);
        $this->fixture->entities->flush();
        $this->fixture->entities->clear();

        return $id->toRfc4122();
    }

    private function storedVerdicts(): StoredVerdicts
    {
        return new StoredVerdicts($this->serializer());
    }

    private function serializer(): SerializerInterface
    {
        return self::getContainer()->get('serializer.stored');
    }
}
