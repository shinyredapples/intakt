<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowSettings;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\InstallSettings;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// Read-only, because the first delivery of the page stops at showing the values in force (#3746, decision D3); saving from it comes later.
final readonly class ShowSettingsController
{
    public function __construct(
        private InstallSettings $settings,
        private LivePageRendering $pages,
    ) {
    }

    #[Route('/settings', name: DashboardRoutes::SHOW_SETTINGS, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        return new Response($this->pages->render($request, 'dashboard/settings.html.twig', [
            'settings' => $this->settings->inForce(),
        ]));
    }
}
