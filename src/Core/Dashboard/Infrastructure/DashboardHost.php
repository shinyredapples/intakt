<?php

declare(strict_types=1);

namespace Intakt\Core\Dashboard\Infrastructure;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Uri\Rfc3986\Uri;

// The one home of the rule, because a second copy could drift and let a site that rebinds its name to loopback read the ledger (design: Dashboard, Who can act).
final readonly class DashboardHost
{
    private const array LOOPBACK_NAMES = ['localhost', '127.0.0.1', '[::1]'];

    private const array DEFAULT_PORTS = ['http' => 80, 'https' => 443];

    /**
     * @param list<string> $listed
     */
    public function __construct(
        #[Autowire('%env(int:DASHBOARD_PORT)%')]
        private int $port,
        // Matched as the browser writes the address, so a proxy on port 80 that forwards the Host it received needs no port in the entry.
        #[Autowire('%env(csv:DASHBOARD_HOSTS)%')]
        private array $listed = [],
    ) {
    }

    public function port(): int
    {
        return $this->port;
    }

    public function isNamedBy(Request $request): bool
    {
        return $this->isLoopbackOnThePort($request) || $this->isListed($request);
    }

    // No Origin leaves a write to the CSRF token, because a client that is no browser sends none; a browser always sends it with a write.
    public function isOriginOf(Request $request): bool
    {
        $origin = $request->headers->get('Origin');

        return null === $origin || ($this->isNamedBy($request) && $this->originOf($origin) === $request->getSchemeAndHttpHost());
    }

    private function isLoopbackOnThePort(Request $request): bool
    {
        return in_array($request->getHost(), self::LOOPBACK_NAMES, true) && $this->port === (int) $request->getPort();
    }

    private function isListed(Request $request): bool
    {
        $listed = array_map(static fn (string $entry): string => strtolower(trim($entry)), $this->listed);

        // Also with the port written out, because getHttpHost() drops the scheme's default port that an entry may name.
        return in_array($request->getHttpHost(), $listed, true) || in_array($request->getHost().':'.$request->getPort(), $listed, true);
    }

    // Written as Request::getSchemeAndHttpHost() writes the same address, so an origin on another scheme or port is another address.
    private function originOf(string $origin): ?string
    {
        $uri = Uri::parse($origin);
        $scheme = $uri?->getScheme();

        if (!$uri instanceof Uri || null === $scheme || !isset(self::DEFAULT_PORTS[$scheme]) || !$this->isBareOrigin($uri)) {
            return null;
        }

        $port = $uri->getPort();

        return $scheme.'://'.$uri->getHost().(null === $port || self::DEFAULT_PORTS[$scheme] === $port ? '' : ':'.$port);
    }

    private function isBareOrigin(Uri $uri): bool
    {
        return null !== $uri->getHost() && null === $uri->getUserInfo() && '' === $uri->getPath() && null === $uri->getQuery() && null === $uri->getFragment();
    }
}
