<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Dashboard\Infrastructure;

use Intakt\Core\Dashboard\Infrastructure\DashboardHost;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

#[CoversClass(DashboardHost::class)]
final class DashboardHostTest extends TestCase
{
    // Shared with the tests of the listener and of the error page, so every user of the rule is tried with the same hosts.
    public const array FOREIGN_HOSTS = [
        'another name' => 'attacker.example:7780',
        'another name without a port' => 'attacker.example',
        'loopback without the port' => 'localhost',
        'loopback with another port' => '127.0.0.1:8080',
        'a name that starts like loopback' => 'localhost.attacker.example:7780',
    ];

    public const array LOOPBACK_HOSTS = [
        'localhost' => 'localhost:7780',
        'IPv4 loopback' => '127.0.0.1:7780',
        'IPv6 loopback' => '[::1]:7780',
    ];

    /**
     * @return iterable<string, array{string}>
     */
    public static function foreignHosts(): iterable
    {
        foreach (self::FOREIGN_HOSTS as $name => $host) {
            yield $name => [$host];
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function loopbackHosts(): iterable
    {
        foreach (self::LOOPBACK_HOSTS as $name => $host) {
            yield $name => [$host];
        }
    }

    #[DataProvider('foreignHosts')]
    public function testAHostThatIsNoLoopbackNameWithTheConfiguredPortDoesNotNameTheDashboard(string $host): void
    {
        self::assertFalse(new DashboardHost(7780)->isNamedBy($this->requestTo($host)));
    }

    #[DataProvider('loopbackHosts')]
    public function testALoopbackNameWithTheConfiguredPortNamesTheDashboard(string $host): void
    {
        self::assertTrue(new DashboardHost(7780)->isNamedBy($this->requestTo($host)));
    }

    public function testOnlyTheConfiguredPortNamesTheDashboard(): void
    {
        $dashboard = new DashboardHost(8080);

        self::assertTrue($dashboard->isNamedBy($this->requestTo('127.0.0.1:8080')));
        self::assertFalse($dashboard->isNamedBy($this->requestTo('127.0.0.1:7780')));
    }

    /**
     * @return iterable<string, array{list<string>, string}>
     */
    public static function listedHosts(): iterable
    {
        yield 'a name a proxy sends without a port' => [['intakt.lan'], 'intakt.lan'];
        yield 'a name with the default http port written out' => [['intakt.lan'], 'intakt.lan:80'];
        yield 'a name in other letter case' => [['Intakt.LAN'], 'intakt.lan'];
        yield 'a name listed with spaces around it' => [[' intakt.lan '], 'intakt.lan'];
        yield 'a name listed with its port' => [['intakt.lan:8080'], 'intakt.lan:8080'];
        yield 'the second of two names' => [['intakt.lan', 'intakt.home.example'], 'intakt.home.example'];
        yield 'a name listed with the default http port' => [['intakt.lan:80'], 'intakt.lan'];
        yield 'a name listed with the default http port, asked for with it' => [['intakt.lan:80'], 'intakt.lan:80'];
    }

    public function testANameListedWithTheDefaultHttpsPortNamesTheDashboardOverHttps(): void
    {
        $request = Request::create('/', server: ['HTTP_HOST' => 'intakt.lan', 'HTTPS' => 'on']);

        self::assertTrue(new DashboardHost(7780, ['intakt.lan:443'])->isNamedBy($request));
    }

    public function testANameListedWithTheDefaultHttpPortIsRefusedWithAnotherPort(): void
    {
        self::assertFalse(new DashboardHost(7780, ['intakt.lan:80'])->isNamedBy($this->requestTo('intakt.lan:8080')));
    }

    /**
     * @param list<string> $listed
     */
    #[DataProvider('listedHosts')]
    public function testAListedHostNameNamesTheDashboard(array $listed, string $host): void
    {
        self::assertTrue(new DashboardHost(7780, $listed)->isNamedBy($this->requestTo($host)));
    }

    #[DataProvider('foreignHosts')]
    public function testAnUnlistedHostIsStillRefusedWhenNamesAreListed(string $host): void
    {
        self::assertFalse(new DashboardHost(7780, ['intakt.lan'])->isNamedBy($this->requestTo($host)));
    }

    public function testAListedNameWithoutAPortIsRefusedWithAnotherPort(): void
    {
        self::assertFalse(new DashboardHost(7780, ['intakt.lan'])->isNamedBy($this->requestTo('intakt.lan:8080')));
    }

    public function testAListedNameWithAPortIsRefusedWithoutIt(): void
    {
        self::assertFalse(new DashboardHost(7780, ['intakt.lan:8080'])->isNamedBy($this->requestTo('intakt.lan')));
    }

    public function testListingANameKeepsTheLoopbackNamesOnTheDashboardPort(): void
    {
        self::assertTrue(new DashboardHost(7780, ['intakt.lan'])->isNamedBy($this->requestTo('localhost:7780')));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function ownOrigins(): iterable
    {
        yield 'localhost' => ['localhost:7780', 'http://localhost:7780'];
        yield 'IPv6 loopback' => ['[::1]:7780', 'http://[::1]:7780'];
        yield 'a listed name over http' => ['intakt.lan', 'http://intakt.lan'];
        yield 'a listed name with the default port written out' => ['intakt.lan', 'http://intakt.lan:80'];
        yield 'a listed name in other letter case' => ['intakt.lan', 'http://INTAKT.lan'];
        yield 'a listed name with its port' => ['intakt.lan:8080', 'http://intakt.lan:8080'];
    }

    #[DataProvider('ownOrigins')]
    public function testAnOriginThatNamesTheRequestedDashboardIsItsOwn(string $host, string $origin): void
    {
        self::assertTrue(new DashboardHost(7780, ['intakt.lan', 'intakt.lan:8080'])->isOriginOf($this->requestFrom($host, $origin)));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function foreignOrigins(): iterable
    {
        yield 'another site' => ['localhost:7780', 'http://attacker.example'];
        yield 'an opaque origin' => ['localhost:7780', 'null'];
        yield 'an empty origin' => ['localhost:7780', ''];
        yield 'loopback on another port' => ['localhost:7780', 'http://localhost:7781'];
        yield 'another loopback name than the request' => ['localhost:7780', 'http://127.0.0.1:7780'];
        yield 'a name that starts like the dashboard' => ['localhost:7780', 'http://localhost.attacker.example:7780'];
        yield 'another scheme' => ['localhost:7780', 'ftp://localhost:7780'];
        yield 'an origin with a path' => ['localhost:7780', 'http://localhost:7780/reviews'];
        yield 'an origin with user info' => ['localhost:7780', 'http://someone@localhost:7780'];
        yield 'an origin with a query' => ['localhost:7780', 'http://localhost:7780?x=1'];
        yield 'a listed name without its port' => ['intakt.lan:8080', 'http://intakt.lan'];
        yield 'an unlisted site that names itself' => ['attacker.example', 'http://attacker.example'];
        yield 'https on the name of an http dashboard' => ['intakt.lan', 'https://intakt.lan'];
        yield 'https on loopback' => ['localhost:7780', 'https://localhost:7780'];
    }

    public function testAnHttpOriginOnTheNameOfAnHttpsDashboardIsForeign(): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_HOST' => 'intakt.lan', 'HTTP_ORIGIN' => 'http://intakt.lan', 'HTTPS' => 'on']);

        self::assertFalse(new DashboardHost(7780, ['intakt.lan'])->isOriginOf($request));
    }

    public function testAnHttpsOriginOnTheNameOfAnHttpsDashboardIsItsOwn(): void
    {
        $request = Request::create('/', 'POST', server: ['HTTP_HOST' => 'intakt.lan', 'HTTP_ORIGIN' => 'https://intakt.lan', 'HTTPS' => 'on']);

        self::assertTrue(new DashboardHost(7780, ['intakt.lan'])->isOriginOf($request));
    }

    #[DataProvider('foreignOrigins')]
    public function testAnOriginThatIsNotTheRequestedDashboardIsForeign(string $host, string $origin): void
    {
        self::assertFalse(new DashboardHost(7780, ['intakt.lan', 'intakt.lan:8080'])->isOriginOf($this->requestFrom($host, $origin)));
    }

    public function testARequestWithoutAnOriginIsLeftToTheFormToken(): void
    {
        self::assertTrue(new DashboardHost(7780)->isOriginOf($this->requestTo('localhost:7780')));
    }

    private function requestTo(string $host): Request
    {
        return Request::create('/', server: ['HTTP_HOST' => $host]);
    }

    private function requestFrom(string $host, string $origin): Request
    {
        return Request::create('/', 'POST', server: ['HTTP_HOST' => $host, 'HTTP_ORIGIN' => $origin]);
    }
}
