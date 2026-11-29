<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowHealth;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\HealthReading;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShowHealthController
{
    public function __construct(
        private HealthReading $health,
        private LivePageRendering $pages,
    ) {
    }

    // Read-only: nothing on the page changes anything until an owner session exists. The static path wins over a project named "health" because the project route has a lower priority.
    #[Route('/projects/health', name: DashboardRoutes::SHOW_HEALTH, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        return new Response($this->pages->render($request, 'dashboard/health.html.twig', ['health' => $this->health->now()]));
    }
}
