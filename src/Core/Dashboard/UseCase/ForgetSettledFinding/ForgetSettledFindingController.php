<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\UseCase\ForgetSettledFinding;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Intakt\Core\Dashboard\Infrastructure\FormPress;
use Intakt\Core\Memory\Contract\MemoryIndex;
use Intakt\Core\Memory\Contract\SettledEntry;
use Intakt\Core\Memory\Contract\SettledFindings;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

// The Host check and the CSRF token guard this route, because the dashboard has no login and reaching its port decides who can act (design: Dashboard, Who can act).
final readonly class ForgetSettledFindingController
{
    public const string TOKEN_ID = 'dashboard_forget_settled_finding';

    public function __construct(
        private SettledFindings $settled,
        private MemoryIndex $index,
        private FormPress $press,
        private UrlGeneratorInterface $urls,
    ) {
    }

    #[Route('/memory/forget', name: DashboardRoutes::FORGET_SETTLED_FINDING, methods: ['POST'])]
    public function __invoke(Request $request): Response
    {
        $this->press->refuseWithoutToken($request, self::TOKEN_ID, 'The form token is missing or wrong, so nothing was deleted.');
        $project = $request->request->getString('project');
        $entry = $this->entryOf($project, $request->request->getString('entry'));
        $this->index->forget($entry->finding);
        $this->press->flash($request, ['success', sprintf('Deleted the settled finding on %s: reviewers are no longer told it is settled.', $entry->finding->code->file)]);

        return new RedirectResponse($this->urls->generate(DashboardRoutes::SHOW_MEMORY, ['project' => $project]), Response::HTTP_SEE_OTHER);
    }

    // Looked up in the named project's own list, so an id posted with another project's name deletes nothing.
    private function entryOf(string $project, string $id): SettledEntry
    {
        return array_find($this->settled->of($project), static fn (SettledEntry $entry): bool => $entry->id === $id)
            ?? throw new NotFoundHttpException('This project\'s memory holds no settled finding with this id.');
    }
}
