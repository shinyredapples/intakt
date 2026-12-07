<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Contract\DashboardRoutes;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;

// A write a page on another site sends from the owner's browser carries that site's Origin, so it is refused before any button acts (design: Dashboard, Who can act).
#[AsEventListener]
final readonly class RefuseForeignOrigin
{
    public function __construct(
        private DashboardHost $dashboard,
    ) {
    }

    public function __invoke(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$this->isDashboardWrite($request) || $this->dashboard->isOriginOf($request)) {
            return;
        }

        $event->setResponse(new Response('This change was sent from another address than the dashboard, so it was refused.', Response::HTTP_FORBIDDEN, ['Content-Type' => 'text/plain; charset=UTF-8']));
    }

    private function isDashboardWrite(Request $request): bool
    {
        return !$request->isMethodSafe() && str_starts_with($request->attributes->getString('_route'), DashboardRoutes::PREFIX);
    }
}
