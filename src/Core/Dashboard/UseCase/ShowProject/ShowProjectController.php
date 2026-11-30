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

    // The name may hold slashes (owner/repo), so it takes the rest of the path; the address yields to the fixed pages under /projects (new) and to the overview address, and ProjectPaths links a name this address cannot reach to ShowProjectOverview.
    #[Route('/projects/{name}', name: DashboardRoutes::SHOW_PROJECT, requirements: ['name' => '.+'], methods: ['GET'], priority: -1)]
    public function __invoke(Request $request, string $name): Response
    {
        $project = $this->cards->of($name) ?? throw new NotFoundHttpException('No such project.');

        return new Response($this->pages->render($request, 'dashboard/project.html.twig', ['project' => $project, 'topics' => [DashboardTopics::projectPage($project->elementId())]]));
    }
}
