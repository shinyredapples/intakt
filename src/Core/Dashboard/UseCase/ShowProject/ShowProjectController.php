<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowProject;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShowProjectController
{
    public function __construct(
        private ProjectCards $cards,
        private LivePageRendering $pages,
    ) {
    }

    // The name may hold slashes (owner/repo), so it takes the path up to the fixed last segment, which keeps a project named like a fixed page under /projects (new) apart from that page.
    #[Route('/projects/{name}/overview', name: DashboardRoutes::SHOW_PROJECT, requirements: ['name' => '.+'], methods: ['GET'])]
    public function __invoke(Request $request, string $name): Response
    {
        $project = $this->cards->of($name) ?? throw new NotFoundHttpException('No such project.');

        return new Response($this->pages->render($request, 'dashboard/project.html.twig', ['project' => $project, 'topics' => [DashboardTopics::projectPage($project->elementId())]]));
    }
}
