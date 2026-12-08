<?php

declare(strict_types=1);

namespace Intakt\Core\Build\UseCase\SizeTask;

use Intakt\Core\Ai\Contract\EnabledAccounts;
use Intakt\Core\Ai\Contract\Provider;
use Intakt\Core\Build\Contract\BuildServices;
use Intakt\Core\Build\Contract\SizingVerdict;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Plain code and not the model decides this split, because the sizing prompt asks only for the size a task earns by itself (docs/design/05-architecture/03-choosing-work.md, step 3).
final readonly class SplitThreshold
{
    // Measured, because builds over 700 changed lines cost about twice the tokens of builds under 300 and are two thirds of the builds that run out of turns (docs/design/05-architecture/03-choosing-work.md, step 3).
    public const int DEFAULT_LINES = 700;

    // The tier that forces a split is lower when the pool is small, because rework on a large change costs the most (docs/design/05-architecture/03-choosing-work.md, step 3); the top of size M in the plan's size scale (docs/plan.md), and reaching it splits, so a task at that top or above is split on a small pool.
    public const int SMALL_POOL_LINES = 400;

    // A one-account install is the small pool, because the planner runs one Developer and one Code reviewer on it (docs/design/05-architecture/06-budget-and-model-planner.md, build slots and panel size).
    private const int SMALL_POOL_ACCOUNTS = 1;

    /**
     * @param array<string, int> $projectLines
     */
    public function __construct(
        private EnabledAccounts $accounts,
        #[Autowire(param: BuildServices::SPLIT_LINES)]
        private array $projectLines,
    ) {
    }

    public function forces(string $project, SizingVerdict $verdict): bool
    {
        return $verdict->estimated_lines >= $this->linesOf($project);
    }

    // The lower of the two on a small pool, so a project that set its tier below the small-pool cap keeps its own.
    private function linesOf(string $project): int
    {
        $lines = $this->projectLines[$project] ?? self::DEFAULT_LINES;

        return $this->poolIsSmall() ? min($lines, self::SMALL_POOL_LINES) : $lines;
    }

    private function poolIsSmall(): bool
    {
        return array_sum(array_map(fn (Provider $provider): int => count($this->accounts->of($provider)), Provider::cases())) <= self::SMALL_POOL_ACCOUNTS;
    }
}
