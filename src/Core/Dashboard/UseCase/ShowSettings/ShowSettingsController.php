<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowSettings;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\InstallSettings;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// Read-only, because a change from the dashboard needs the owner session, which is not built yet (docs/design/05-architecture/13-dashboard.md, Only the owner).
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
