<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ShowMemory;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\LivePageRendering;
use Intakt\Core\Memory\Contract\ProjectMemoryNeedsEmbeddingModel;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFindings;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;

final readonly class ShowMemoryController
{
    public function __construct(
        private SettledFindings $settled,
        private LivePageRendering $pages,
    ) {
    }

    // The project is a query parameter, not a path segment, because a project's name is free text and /projects/<name> already has to yield to fixed pages.
    #[Route('/memory', name: DashboardRoutes::SHOW_MEMORY, methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $project = $request->query->getString('project');

        if ('' === $project) {
            throw new NotFoundHttpException('Name a project to see its memory.');
        }

        return new Response($this->pages->render($request, 'dashboard/memory.html.twig', ['project' => $project, ...$this->settledOf($project)]));
    }

    /**
     * @return array{entries: list<SettledEntry>, unavailable: ?string}
     */
    private function settledOf(string $project): array
    {
        try {
            return ['entries' => $this->settled->of($project), 'unavailable' => null];
        } catch (ProjectMemoryNeedsEmbeddingModel $missing) {
            // Nothing can have been settled without an embedding model either, so the page says why it is empty instead of failing.
            return ['entries' => [], 'unavailable' => $missing->getMessage()];
        }
    }
}
