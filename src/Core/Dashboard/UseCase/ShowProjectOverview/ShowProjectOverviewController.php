<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowProjectOverview;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Contract\DashboardTopics;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Dashboard\Infrastructure\ProjectCards;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

// A second address is needed because a project's /projects/<name> can be another page (new) or another project's overview; the greedy name takes everything before the last /overview, so every name reaches its own page here.
final readonly class ShowProjectOverviewController
{
    public function __construct(
        private ProjectCards $cards,
        private LivePageRendering $pages,
    ) {
    }

    #[Route('/projects/{name}/overview', name: DashboardRoutes::SHOW_PROJECT_OVERVIEW, requirements: ['name' => '.+'], methods: ['GET'])]
    public function __invoke(Request $request, string $name): Response
    {
        $project = $this->cards->of($name) ?? throw new NotFoundHttpException('No such project.');

        return new Response($this->pages->render($request, 'dashboard/project.html.twig', ['project' => $project, 'topics' => [DashboardTopics::projectPage($project->elementId())]]));
    }
}
