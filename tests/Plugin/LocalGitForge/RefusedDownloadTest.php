<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\LocalGitForge;

use Intakt\Plugin\LocalGitForge\UseCase\BootHead\RefusedDownload;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(RefusedDownload::class)]
final class RefusedDownloadTest extends TestCase
{
    private const array REGISTRIES = ['repo.packagist.org', 'codeload.github.com', 'github.com'];

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedDownloads(): iterable
    {
        yield 'a 429 over HTTP/2' => [ComposerLog::answered('HTTP/2 429')];
        yield 'a 429 over HTTP/2 with the space Composer leaves for an empty reason' => [ComposerLog::answered('HTTP/2 429 ')];
        yield 'a 429 with its reason phrase' => [ComposerLog::answered('HTTP/1.1 429 Too Many Requests')];
        yield 'a 429 whose wait is too long for Composer' => [ComposerLog::answered('HTTP/2 429 , the server asked to retry in 120s which is longer than the 60s Composer is willing to wait, try again later')];
        yield 'the lowest server error' => [ComposerLog::answered('HTTP/2 500 ')];
        yield 'the highest server error' => [ComposerLog::answered('HTTP/2 599 ')];
        yield 'a server error of the package index' => [ComposerLog::answered('HTTP/2 503 ', 'https://repo.packagist.org/packages.json')];
        yield 'a 429 as the last line, without the exception box' => [ComposerLog::lineOnly(sprintf('The "%s" file could not be downloaded (HTTP/2 429)', ComposerLog::PACKAGE))];
        yield 'a host that does not resolve' => [ComposerLog::failedWith('curl error 6 while downloading '.ComposerLog::PACKAGE.': Could not resolve host: codeload.github.com')];
        yield 'a refused connection' => [ComposerLog::failedWith('curl error 7 while downloading '.ComposerLog::PACKAGE.': Failed to connect to codeload.github.com port 443 after 0 ms: Could not connect to server')];
        yield 'a timeout' => [ComposerLog::failedWith('curl error 28 while downloading '.ComposerLog::PACKAGE.': Connection timed out after 10001 milliseconds')];
        yield 'an egress proxy that could not reach the host' => [ComposerLog::failedWith('curl error 56 while downloading '.ComposerLog::PACKAGE.': CONNECT tunnel failed, response 502')];
        yield 'a clone of a package without an archive' => [ComposerLog::failedWith(self::clone('The requested URL returned error: 429'))];
        yield 'a clone from a host that does not resolve' => [ComposerLog::failedWith(self::clone('Could not resolve host: github.com'))];
    }

    #[DataProvider('refusedDownloads')]
    public function testARegistryHostThatAnswered429Or5xxOrWasNotReachedIsARefusedDownload(string $log): void
    {
        self::assertTrue(RefusedDownload::endedInstall(trim($log), self::REGISTRIES));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function definiteFailures(): iterable
    {
        yield 'an empty log' => [''];
        yield 'a lock file that does not match' => ["Installing dependencies from lock file (including require-dev)\n- Required package \"foo/bar\" is not present in the lock file."];
        yield 'a platform requirement' => ["Your lock file does not contain a compatible set of packages. Please run composer update.\n\n  Problem 1\n    - Root composer.json requires PHP extension ext-foo * but it is missing from your system."];
        yield 'a failing plugin' => [ComposerLog::box('The plugin could not write its file.')];
        yield 'a 403' => [ComposerLog::answered('HTTP/2 403 ')];
        yield 'a 404' => [ComposerLog::answered('HTTP/2 404 ')];
        yield 'a 428, just below the rate limit' => [ComposerLog::answered('HTTP/2 428 ')];
        yield 'a 499, just below the server errors' => [ComposerLog::answered('HTTP/2 499 ')];
        yield 'a 600, just above the server errors' => [ComposerLog::answered('HTTP/2 600 ')];
        yield 'a host outside the registries' => [ComposerLog::answered('HTTP/2 429 ', 'https://packages.example.com/phpstan.zip')];
        yield 'a host that only starts like a registry' => [ComposerLog::answered('HTTP/2 429 ', 'https://codeload.github.com.example.com/phpstan.zip')];
        yield 'a registry named only in the user part' => [ComposerLog::answered('HTTP/2 429 ', 'https://codeload.github.com@example.com/phpstan.zip')];
        yield 'an address that is no URL' => [ComposerLog::answered('HTTP/2 429 ', 'https://[codeload.github.com/phpstan.zip')];
        yield 'a host the egress proxy does not allow' => [ComposerLog::failedWith('curl error 56 while downloading '.ComposerLog::PACKAGE.': CONNECT tunnel failed, response 403')];
        yield 'an invalid certificate' => [ComposerLog::failedWith('curl error 60 while downloading '.ComposerLog::PACKAGE.': SSL certificate problem')];
        yield 'a clone of a repository that is gone' => [ComposerLog::failedWith(self::clone('The requested URL returned error: 404'))];
        yield 'a failure that only quotes a refused download' => [ComposerLog::box(sprintf('The plugin says: The "%s" file could not be downloaded (HTTP/2 429)', ComposerLog::PACKAGE))];
        yield 'a refused download before another failure in the exception box' => [ComposerLog::answered('HTTP/2 429 ')."\n".ComposerLog::box('The plugin could not write its file.')];
        yield 'a refused download before another failure without a box' => [ComposerLog::lineOnly(sprintf('The "%s" file could not be downloaded (HTTP/2 429)', ComposerLog::PACKAGE))."\nThe checksum verification of the file failed."];
    }

    #[DataProvider('definiteFailures')]
    public function testAnyOtherEndOfTheInstallIsNoRefusedDownload(string $log): void
    {
        self::assertFalse(RefusedDownload::endedInstall(trim($log), self::REGISTRIES));
    }

    public function testATransferCutOffWithCurlError18CountsLikeAConnectionLostWithError56(): void
    {
        $logs = [
            18 => ComposerLog::cutOff(),
            56 => ComposerLog::failedWith('curl error 56 while downloading '.ComposerLog::PACKAGE.': Recv failure: Connection reset by peer'),
        ];

        $refused = array_map(static fn (string $log): bool => RefusedDownload::endedInstall(trim($log), self::REGISTRIES), $logs);

        self::assertSame([18 => true, 56 => true], $refused);
    }

    public function testATransferCutOffWithCurlError18CountsOnlyForARegistryHost(): void
    {
        $logs = [
            'registry' => ComposerLog::cutOff('https://codeload.github.com/phpstan.zip'),
            'other host' => ComposerLog::cutOff('https://packages.example.com/phpstan.zip'),
        ];

        $refused = array_map(static fn (string $log): bool => RefusedDownload::endedInstall(trim($log), self::REGISTRIES), $logs);

        self::assertSame(['registry' => true, 'other host' => false], $refused);
    }

    private static function clone(string $why): string
    {
        return "Failed to execute git clone --mirror -- https://github.com/acme/widgets.git /tmp/composer/vcs/https---github.com-acme-widgets.git/\n\nCloning into bare repository '/tmp/composer/vcs/https---github.com-acme-widgets.git'...\nfatal: unable to access 'https://github.com/acme/widgets.git/': ".$why;
    }
}
