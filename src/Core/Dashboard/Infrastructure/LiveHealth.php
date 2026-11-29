<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Contract\LiveEvent;
use Intakt\Core\Dashboard\Contract\LiveUpdates;
use Psr\Log\LoggerInterface;
use Throwable;
use Twig\Environment;

final readonly class LiveHealth
{
    public const string TEMPLATE = 'dashboard/stream/health.stream.html.twig';

    public function __construct(
        private HealthReading $health,
        private HealthObservations $observations,
        private Environment $twig,
        private LiveUpdates $updates,
        private LoggerInterface $logger,
    ) {
    }

    public function publishLatest(): void
    {
        try {
            // Kept before the push, so the Projects badge follows the scheduler even while the hub is down; only this push keeps it, under the push lock, so a Health page load never overwrites a newer count.
            $health = $this->observations->observed($this->health->now());
            $this->updates->publish(new LiveEvent(DashboardTopics::SHELL, $this->twig->render(self::TEMPLATE, ['health' => $health])));
            // Boundary: logs a failed health update and swallows it, because the page is a view and a round update must never fail over it.
        } catch (Throwable $failure) {
            $this->logger->warning('The health page was not published.', ['exception' => $failure]);
        }
    }
}
