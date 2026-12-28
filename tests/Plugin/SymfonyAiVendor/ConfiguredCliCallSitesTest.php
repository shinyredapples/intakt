<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\SymfonyAiVendor;

use Intakt\Core\Ai\Contract\CliCallLocation;
use Intakt\Core\Ai\Contract\CliCallSite;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Ai\Contract\ResolvedModel;
use Intakt\Core\Ai\Contract\Tier;
use Intakt\Core\Ai\Contract\TierNotMapped;
use Intakt\Core\Ai\Contract\TierResolver;
use Intakt\Core\Git\Contract\Paths;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\ChangeDecision;
use Intakt\Core\Review\Contract\ChangeDescription;
use Intakt\Core\Review\Contract\Decision;
use Intakt\Core\Review\Contract\Labels;
use Intakt\Core\Review\Contract\Panel;
use Intakt\Core\Review\Contract\PanelNotConfigured;
use Intakt\Core\Review\Contract\PanelReviewer;
use Intakt\Core\Review\Contract\PanelVerdict;
use Intakt\Core\Review\Contract\PathGlob;
use Intakt\Core\Review\Contract\QuorumPolicy;
use Intakt\Core\Review\Contract\ReviewerModel;
use Intakt\Core\Review\Contract\ReviewerRole;
use Intakt\Core\Review\Contract\ReviewLane;
use Intakt\Core\Review\Contract\Verdict;
use Intakt\Core\Review\Domain\TechnicalWriterTrigger;
use Intakt\Core\Review\Infrastructure\ConfiguredPanels;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\ConfiguredCliCallSites;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ConfiguredCliCallSites::class)]
#[CoversClass(ConfiguredPanels::class)]
#[UsesClass(CliCallSite::class)]
#[UsesClass(CliCallLocation::class)]
#[UsesClass(ContainerEngine::class)]
#[UsesClass(ResolvedModel::class)]
#[UsesClass(Provider::class)]
#[UsesClass(Tier::class)]
#[UsesClass(TierNotMapped::class)]
#[UsesClass(Panel::class)]
#[UsesClass(PanelReviewer::class)]
#[UsesClass(PanelNotConfigured::class)]
#[UsesClass(QuorumPolicy::class)]
#[UsesClass(ReviewerRole::class)]
#[UsesClass(ReviewerModel::class)]
#[UsesClass(ChangeDescription::class)]
#[UsesClass(Paths::class)]
#[UsesClass(Labels::class)]
#[UsesClass(PathGlob::class)]
#[UsesClass(ReviewLane::class)]
#[UsesClass(Decision::class)]
#[UsesClass(ChangeDecision::class)]
#[UsesClass(PanelVerdict::class)]
#[UsesClass(Verdict::class)]
#[UsesClass(TechnicalWriterTrigger::class)]
final class ConfiguredCliCallSitesTest extends TestCase
{
    public function testAReviewerRunsInTheProcessWhenNoEngineIsNamed(): void
    {
        self::assertContains('reviewer docs: in process', $this->labels(null, Tier::Standard));
    }

    public function testAReviewerRunsInAReviewJobWhenAnEngineIsNamed(): void
    {
        self::assertContains('reviewer docs: review job', $this->labels('docker', Tier::Standard));
    }

    public function testTheJudgeSizingAndEscalationStayInTheProcessWithAnEngine(): void
    {
        self::assertContains('judge: in process', $this->labels('docker', Tier::Light));
        self::assertContains('sizing: in process', $this->labels('docker', Tier::Standard));
        self::assertContains('escalation review: in process', $this->labels('docker', Tier::Strong));
    }

    public function testATierSharedByAReviewerAndTheJudgeListsBothLocations(): void
    {
        $labels = $this->labels('docker', Tier::Light);

        self::assertContains('reviewer lint: review job', $labels);
        self::assertContains('judge: in process', $labels);
    }

    public function testAConditionalReviewerAndTheWriterAppearOnEveryTierTheyCanReach(): void
    {
        self::assertContains('reviewer security: in process', $this->labels(null, Tier::Strong));
        self::assertContains('reviewer security: in process', $this->labels(null, Tier::Light));
        self::assertContains('reviewer technical_writer: in process', $this->labels(null, Tier::Light));
    }

    public function testATierThatMapsToAnApiProviderHasNoCliCalls(): void
    {
        self::assertSame([], $this->sites(null, ['light' => 'anthropic'])->of('alpha', Tier::Light));
    }

    public function testATierThatMapsToCodexListsItsCallsAsAClaudeCodeTierDoes(): void
    {
        $labels = array_map(static fn (CliCallSite $site): string => $site->label(), $this->sites('docker', ['light' => 'codex'])->of('alpha', Tier::Light));

        self::assertContains('reviewer lint: review job', $labels);
        self::assertContains('judge: in process', $labels);
    }

    public function testAProjectWithoutAPanelStillListsTheInProcessCallers(): void
    {
        $sites = new ConfiguredCliCallSites($this->resolver(self::tiers(['light' => 'claude_code'])), new ConfiguredPanels([], []), new ContainerEngine('docker'));

        self::assertSame(['judge: in process'], array_map(static fn (CliCallSite $site): string => $site->label(), $sites->of('alpha', Tier::Light)));
    }

    public function testAnUnsupportedEngineIsReportedAsRefusedForReviewers(): void
    {
        $labels = $this->labels('podman', Tier::Standard);

        self::assertContains('reviewer docs: refused: unsupported container engine', $labels);
        self::assertContains('sizing: in process', $labels);
    }

    public function testAnEnabledClaudeCodeSubstituteDoesNotMakeAnApiTierListCalls(): void
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('configured')->willReturn(new ResolvedModel(Provider::Anthropic, 'm'));
        $resolver->method('substitutes')->willReturn([new ResolvedModel(Provider::ClaudeCode, 'f')]);
        $panels = new ConfiguredPanels(['alpha' => ['quorum' => 'majority', 'reviewers' => [self::reviewer('docs', 'light')]]], ['alpha' => ['tiers' => self::tiers(['light' => 'anthropic'])]]);
        $sites = new ConfiguredCliCallSites($resolver, $panels, new ContainerEngine('docker'));

        self::assertSame([], $sites->of('alpha', Tier::Light));
    }

    public function testAnApiTiersReviewersGoToAJobOnceACliAnswersThem(): void
    {
        self::assertTrue($this->sites('docker', ['light' => 'anthropic'])->sendsReviewersToAJob('alpha', Tier::Light));
    }

    public function testNoReviewerGoesToAJobWithoutASupportedEngine(): void
    {
        self::assertFalse($this->sites(null, [])->sendsReviewersToAJob('alpha', Tier::Light));
        self::assertFalse($this->sites('podman', [])->sendsReviewersToAJob('alpha', Tier::Light));
    }

    public function testATierOnlyTheProcessUsesSendsNoReviewerToAJob(): void
    {
        $sites = new ConfiguredCliCallSites($this->resolver(self::tiers(['light' => 'claude_code'])), new ConfiguredPanels([], []), new ContainerEngine('docker'));

        self::assertFalse($sites->sendsReviewersToAJob('alpha', Tier::Light));
    }

    /**
     * @return list<string>
     */
    private function labels(?string $engine, Tier $tier): array
    {
        return array_map(static fn (CliCallSite $site): string => $site->label(), $this->sites($engine, [])->of('alpha', $tier));
    }

    /**
     * @param array<string, string> $override
     */
    private function sites(?string $engine, array $override): ConfiguredCliCallSites
    {
        $tiers = self::tiers($override + ['strong' => 'claude_code', 'standard' => 'claude_code', 'light' => 'claude_code']);
        $panels = new ConfiguredPanels(['alpha' => [
            'quorum' => 'majority',
            'reviewers' => [self::reviewer('docs', 'standard'), self::reviewer('lint', 'light')],
            'rules' => [['min_lines' => 10, 'reviewers' => [self::reviewer('security', 'strong')]]],
            'technical_writer' => ['tier' => 'light', 'provider' => 'claude_code', 'prompt' => 'Docs.', 'budget' => 5, 'paths' => ['docs/**']],
        ]], ['alpha' => ['tiers' => $tiers]]);

        return new ConfiguredCliCallSites($this->resolver($tiers), $panels, new ContainerEngine($engine));
    }

    /**
     * @param array<string, string> $providers
     *
     * @return array<string, array{provider: string}>
     */
    private static function tiers(array $providers): array
    {
        return array_map(static fn (string $provider): array => ['provider' => $provider], $providers);
    }

    /**
     * @param array<string, array{provider: string}> $tiers
     */
    private function resolver(array $tiers): TierResolver
    {
        $resolver = self::createStub(TierResolver::class);
        $resolver->method('configured')->willReturnCallback(static fn (string $project, Tier $tier): ResolvedModel => isset($tiers[$tier->value])
            ? new ResolvedModel(Provider::from($tiers[$tier->value]['provider']), 'm')
            : throw new TierNotMapped($project, $tier));

        return $resolver;
    }

    /**
     * @param non-empty-string $role
     *
     * @return array{role: non-empty-string, tier: string, provider: string, prompt: non-empty-string, budget: positive-int}
     */
    private static function reviewer(string $role, string $tier): array
    {
        return ['role' => $role, 'tier' => $tier, 'provider' => 'claude_code', 'prompt' => 'Look.', 'budget' => 5];
    }
}
