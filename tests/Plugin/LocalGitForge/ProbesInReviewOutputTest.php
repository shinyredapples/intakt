<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Budget\Contract\Cost;
use Intakt\Core\Job\Contract\ContainerEngine;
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
#[UsesClass(ContainerEngine::class)]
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
        $lines = $this->reportOn(null)->asLines($this->review());

        self::assertContains('probes: unavailable, no container engine is set, so reviews run inside Intakt with the read-only review tools', $lines);
    }

    public function testARoundBlockedBeforeAnyReviewerStartedDoesNotClaimReviewersRan(): void
    {
        $review = new ChangeReview('0192a000-0000-7000-8000-000000000001', 1, Decision::Blocked, [], [], RoundTokens::of(0, new TokenFigures(0, 0, 0, 0, 0)), Cost::none(), new BlockReasons('No reviewer started.'));

        $probes = array_values(array_filter($this->reportOn(null)->asLines($review), static fn (string $line): bool => str_starts_with($line, 'probes:')));

        self::assertCount(1, $probes);
        self::assertStringNotContainsString('reviewers ran', $probes[0]);
    }

    public function testAReviewOnAnInstallWithoutAContainerEngineSaysProbesAreUnavailableInTheJson(): void
    {
        self::assertSame('unavailable', $this->documentOf($this->reportOn(null)->asJson($this->review()))['probes']);
    }

    public function testAReviewOnAnInstallWithAContainerEngineClaimsNoProbeRan(): void
    {
        $report = $this->reportOn('docker');

        self::assertContains('probes: not available yet, an engine value is set but probes are not built yet', $report->asLines($this->review()));
        self::assertSame('not_yet_built', $this->documentOf($report->asJson($this->review()))['probes']);
    }

    // The review already recorded its reviewers as failed for this value, so the output must still print instead of throwing.
    public function testAReviewOnAnInstallWithARefusedEngineValueStillPrintsItsOutput(): void
    {
        self::assertContains('probes: not available yet, an engine value is set but probes are not built yet', $this->reportOn('podman')->asLines($this->review()));
    }

    #[TestWith([null])]
    #[TestWith(['docker'])]
    public function testTheJsonOutputWithTheProbesFieldValidatesAgainstTheDocumentedSchema(?string $engine): void
    {
        self::assertSame([], $this->schemaErrors($this->reportOn($engine)->asJson($this->review())));
    }

    public function testTheSchemaRefusesAnOutputWithoutItsProbes(): void
    {
        $document = $this->documentOf($this->reportOn(null)->asJson($this->review()));
        unset($document['probes']);

        self::assertNotSame([], $this->schemaErrors(json_encode($document, JSON_THROW_ON_ERROR)));
    }

    public function testTheSchemaRefusesAProbesValueItDoesNotDocument(): void
    {
        $document = $this->documentOf($this->reportOn(null)->asJson($this->review()));
        $document['probes'] = 'ran';

        self::assertNotSame([], $this->schemaErrors(json_encode($document, JSON_THROW_ON_ERROR)));
    }

    private function reportOn(?string $engine): ReviewReport
    {
        return new ReviewReport(StoredSerializerFactory::create(), new ContainerEngine($engine));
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
