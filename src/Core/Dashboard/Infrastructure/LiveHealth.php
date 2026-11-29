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
        private Environment $twig,
        private LiveUpdates $updates,
        private LoggerInterface $logger,
    ) {
    }

    public function publishLatest(): void
    {
        try {
            $this->updates->publish(new LiveEvent(DashboardTopics::SHELL, $this->twig->render(self::TEMPLATE, ['health' => $this->health->now()])));
            // Boundary: logs a failed health update and swallows it, because the page is a view and a round update must never fail over it.
        } catch (Throwable $failure) {
            $this->logger->warning('The health page was not published.', ['exception' => $failure]);
        }
    }
}
