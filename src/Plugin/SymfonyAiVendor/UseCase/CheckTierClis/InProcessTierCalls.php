<?php

declare(strict_types=1);

namespace Intakt\Plugin\SymfonyAiVendor\UseCase\CheckTierClis;

use Intakt\Core\Ai\Contract\AiServices;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Job\Contract\ContainerEngine;
use Intakt\Core\Review\Contract\ReviewServices;
use Intakt\Plugin\SymfonyAiVendor\Infrastructure\JobRoute;
use Intakt\Plugin\Vendor\Contract\EscalationReviews;
use Intakt\Plugin\Vendor\Contract\Vendor;
use InvalidArgumentException;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Which configured tier calls run a subscription CLI in Intakt's own process: the judge and the escalation review always do, a Code reviewer only when JobRoute does not move its call into a review job, whose image ships both CLIs.
final readonly class InProcessTierCalls
{
    /**
     * @param array<int|string, array{tiers: array<string, array{provider: string, substitutes: list<array{provider: string}>}>}>                                                                                                     $projects
     * @param array<int|string, array{reviewers: list<array{tier: string, provider: string}>, rules?: list<array{reviewers: list<array{tier: string, provider: string}>}>, technical_writer?: array{tier: string, provider: string}}> $panels
     */
    public function __construct(
        #[Autowire(param: AiServices::PROJECTS)]
        private array $projects,
        #[Autowire(param: ReviewServices::PANELS)]
        private array $panels,
        private ContainerEngine $engine,
    ) {
    }

    /**
     * @return list<LocalTierCall>
     *
     * @throws InvalidArgumentException
     */
    public function all(): array
    {
        $calls = [];

        foreach ($this->projects as $project => $settings) {
            $project = (string) $project;
            $calls = [
                ...$calls,
                ...$this->callsOf($project, Vendor::JUDGE_TIER->value, InProcessCaller::Judge),
                ...$this->callsOf($project, EscalationReviews::TIER->value, InProcessCaller::Escalation),
            ];

            foreach ($this->reviewerTiers($project) as $tier) {
                $calls = [...$calls, ...array_filter($this->callsOf($project, $tier, InProcessCaller::Reviewer), $this->staysInProcess(...))];
            }
        }

        return array_values($calls);
    }

    // The tier's own provider and every substitute, because a call reaches a substitute when the tier's provider has no free account.
    /**
     * @return list<LocalTierCall>
     */
    private function callsOf(string $project, string $tier, InProcessCaller $caller): array
    {
        $mapping = $this->projects[$project]['tiers'][$tier] ?? null;

        if (null === $mapping) {
            return [];
        }

        $calls = [];

        foreach ([$mapping['provider'], ...array_column($mapping['substitutes'], 'provider')] as $value) {
            $provider = Provider::from($value);
            $cli = $provider->cli();

            if (null !== $cli) {
                $calls[] = new LocalTierCall($project, $tier, $provider, $caller, $cli);
            }
        }

        return $calls;
    }

    // Every tier a reviewer of the project can run on: its own, and each tier a `model:` label can move it to, which is any tier mapped to its own provider (ConfiguredPanels).
    /**
     * @return list<string>
     */
    private function reviewerTiers(string $project): array
    {
        $panel = $this->panels[$project] ?? null;

        if (null === $panel) {
            return [];
        }

        $reviewers = [...$panel['reviewers'], ...array_merge(...array_column($panel['rules'] ?? [], 'reviewers'))];

        if (isset($panel['technical_writer'])) {
            $reviewers[] = $panel['technical_writer'];
        }

        $tiers = [];

        foreach ($reviewers as $reviewer) {
            $tiers = [...$tiers, $reviewer['tier'], ...$this->tiersMappedTo($project, $reviewer['provider'])];
        }

        return array_values(array_unique($tiers));
    }

    /**
     * @return list<string>
     */
    private function tiersMappedTo(string $project, string $provider): array
    {
        $mapped = array_filter($this->projects[$project]['tiers'], static fn (array $mapping): bool => $provider === $mapping['provider']);

        return array_map(strval(...), array_keys($mapped));
    }

    /**
     * @throws InvalidArgumentException
     */
    private function staysInProcess(LocalTierCall $call): bool
    {
        return !$this->engine->isConfigured() || !JobRoute::takesProvider($call->provider);
    }
}
