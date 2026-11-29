<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Symfony\Component\HttpClient\Response\MockResponse;

// Answers the engine's kill call when it carries a signal, apart from the fake engine, so a test sees a signalled job apart from a killed one as on a real engine.
final class FakeContainerSignals
{
    /** @var list<string> */
    private array $windingDown = [];

    /** @var list<string> */
    private array $endingFirst = [];

    /** @var array<string, list<string>> */
    private array $signals = [];

    /** @var list<string> */
    private array $kills = [];

    public function windDownOnSignal(string $job): void
    {
        $this->windingDown[] = $job;
    }

    public function endBeforeTheSignal(string $job): void
    {
        $this->endingFirst[] = $job;
    }

    /**
     * @return list<string>
     */
    public function signalsOf(string $job): array
    {
        return $this->signals[$job] ?? [];
    }

    public function killed(string $job): void
    {
        $this->kills[] = $job;
    }

    public function wasKilled(string $job): bool
    {
        return in_array($job, $this->kills, true);
    }

    // Null for a kill without a signal, because the engine answers a plain kill itself; a job that winds down ends with exit code 0, because build.sh exits with 0 once it has bundled.
    public function answer(FakeContainer $container, mixed $query): ?MockResponse
    {
        $signal = is_array($query) ? $query['signal'] ?? null : null;

        if (!is_string($signal)) {
            return null;
        }

        if (in_array($container->job, $this->endingFirst, true)) {
            [$container->running, $container->exitCode] = [false, 0];

            return new MockResponse(json_encode(['message' => 'container is not running'], JSON_THROW_ON_ERROR), ['http_code' => 409]);
        }

        $this->signals[$container->job][] = $signal;

        if (in_array($container->job, $this->windingDown, true)) {
            [$container->running, $container->exitCode] = [false, 0];
        }

        return new MockResponse('', ['http_code' => 204]);
    }
}
