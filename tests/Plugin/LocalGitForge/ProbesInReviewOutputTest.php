<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Platform\Contract\FigureKind;
use Intakt\Core\Platform\Contract\Figures;
use Intakt\Core\Review\Contract\BlockReasons;
use Intakt\Core\Review\Contract\ChangeReview;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\RoundTokens;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Plugin\LocalGitForge\Infrastructure\VisiblePath;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ProbeAvailability;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewExit;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewOutput;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewOutputVerdict;
use Intakt\Plugin\LocalGitForge\UseCase\ReviewChange\ReviewReport;
use Intakt\Plugin\SymfonyAiVendor\Contract\TokenFigures;
use Intakt\Tests\Support\StoredSerializerFactory;
use JsonSchema\Validator;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ProbeAvailability::class)]
#[CoversClass(ReviewReport::class)]
#[UsesClass(VisiblePath::class)]
#[UsesClass(ReviewExit::class)]
#[UsesClass(ReviewOutput::class)]
#[UsesClass(ReviewOutputVerdict::class)]
#[UsesClass(RoundTokens::class)]
#[UsesClass(BlockReasons::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Figures::class)]
#[UsesClass(FigureKind::class)]
#[UsesClass(TokenFigures::class)]
final class ProbesInReviewOutputTest extends TestCase
{
    private const string SCHEMA = __DIR__.'/../../../docs/user/review-output.schema.json';

    public function testAReviewOnAnInstallWithoutAContainerEngineSaysProbesAreUnavailableInTheText(): void
    {
        $lines = $this->report()->asLines($this->review(), ProbeAvailability::Unavailable);

        self::assertContains('probes: unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools', $lines);
    }

    public function testAReportNobodyRanTheCanaryForSaysProbesAreUnavailable(): void
    {
        self::assertSame('unavailable', $this->documentOf($this->report()->asJson($this->review()))['probes']);
    }

    public function testARoundBlockedBeforeAnyReviewerStartedDoesNotClaimReviewersRan(): void
    {
        $review = new ChangeReview('0192a000-0000-7000-8000-000000000001', 1, Decision::Blocked, [], [], RoundTokens::of(0, new TokenFigures(0, 0, 0, 0, 0)), Cost::none(), new BlockReasons('No reviewer started.'));

        $probes = array_values(array_filter($this->report()->asLines($review, ProbeAvailability::Available), static fn (string $line): bool => str_starts_with($line, 'probes:')));

        self::assertCount(1, $probes);
        self::assertStringNotContainsString('reviewers ran', $probes[0]);
    }

    public function testAReviewOnAnInstallWithoutAContainerEngineSaysProbesAreUnavailableInTheJson(): void
    {
        self::assertSame('unavailable', $this->documentOf($this->report()->asJson($this->review(), ProbeAvailability::Unavailable))['probes']);
    }

    public function testAReviewWhoseCanaryPassedSaysProbesAreAvailableWithoutClaimingAReviewerRanOne(): void
    {
        $report = $this->report();

        self::assertContains('probes: available, the canary probe passed at the head, though reviewers of a local round run no probes', $report->asLines($this->review(), ProbeAvailability::Available));
        self::assertSame('available', $this->documentOf($report->asJson($this->review(), ProbeAvailability::Available))['probes']);
    }

    public function testAReviewWhoseCanaryFailedSaysProbesAreUnavailableAndCarriesNoProbeFindings(): void
    {
        $report = $this->report();
        $document = $this->documentOf($report->asJson($this->review(), ProbeAvailability::CanaryFailed));

        self::assertContains('probes: unavailable, the canary probe failed at the head, so the probe path is broken and gives no findings', $report->asLines($this->review(), ProbeAvailability::CanaryFailed));
        self::assertSame('canary_failed', $document['probes']);
        self::assertSame([], $document['act_list']);
    }

    #[TestWith([ProbeAvailability::Unavailable])]
    #[TestWith([ProbeAvailability::Available])]
    #[TestWith([ProbeAvailability::CanaryFailed])]
    public function testTheJsonOutputWithTheProbesFieldValidatesAgainstTheDocumentedSchema(ProbeAvailability $probes): void
    {
        self::assertSame([], $this->schemaErrors($this->report()->asJson($this->review(), $probes)));
    }

    public function testTheSchemaRefusesAnOutputWithoutItsProbes(): void
    {
        $document = $this->documentOf($this->report()->asJson($this->review()));
        unset($document['probes']);

        self::assertNotSame([], $this->schemaErrors(json_encode($document, JSON_THROW_ON_ERROR)));
    }

    #[TestWith(['ran'])]
    #[TestWith(['not_yet_built'])]
    public function testTheSchemaRefusesAProbesValueItDoesNotDocument(string $value): void
    {
        $document = $this->documentOf($this->report()->asJson($this->review()));
        $document['probes'] = $value;

        self::assertNotSame([], $this->schemaErrors(json_encode($document, JSON_THROW_ON_ERROR)));
    }

    private function report(): ReviewReport
    {
        return new ReviewReport(StoredSerializerFactory::create());
    }

    private function review(): ChangeReview
    {
        $verdicts = [new PanelVerdict(Tier::Strong, new Verdict(Decision::Approve, [], [], []))];

        return new ChangeReview('0192a000-0000-7000-8000-000000000000', 1, Decision::Approve, $verdicts, [], RoundTokens::of(1, new TokenFigures(100, 0, 0, 0, 20)), Cost::inUsd(0.0001), new BlockReasons());
    }

    /**
     * @return array<mixed>
     */
    private function documentOf(string $json): array
    {
        $document = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($document);

        return $document;
    }

    /**
     * @return list<mixed>
     */
    private function schemaErrors(string $output): array
    {
        $validator = new Validator();
        $document = json_decode($output, flags: JSON_THROW_ON_ERROR);
        $validator->validate($document, json_decode((string) file_get_contents(self::SCHEMA)));

        return array_values($validator->getErrors());
    }
}
