<?php

declare(strict_types=1);

namespace Intakt\Tests\Plugin\GitHubForge;

use Generator;
use Intakt\Plugin\Forge\Contract\ForgeCredentialsRefused;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;
use Intakt\Plugin\GitHubForge\Domain\ExpectedInstallation;
use Intakt\Plugin\GitHubForge\Infrastructure\AppJwt;
use Intakt\Plugin\GitHubForge\Infrastructure\CheckedInstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubCalls;
use Intakt\Plugin\GitHubForge\Infrastructure\GitHubJobLogs;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReadBack;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationReader;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokenMinter;
use Intakt\Plugin\GitHubForge\Infrastructure\InstallationTokens;
use Intakt\Plugin\GitHubForge\Infrastructure\RepositoryAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\ResponseInterface;

#[CoversClass(GitHubJobLogs::class)]
#[UsesClass(GitHubCalls::class)]
#[UsesClass(CheckedInstallationTokens::class)]
#[UsesClass(InstallationTokens::class)]
#[UsesClass(RepositoryAddress::class)]
final class GitHubJobLogsTest extends TestCase
{
    private const string TOKEN = 'installation-secret';
    private const string LOGS = 'https://api.github.com/repos/acme/widget/actions/jobs/42/logs';
    // Made up in the shape of GitHub's signed storage address, because a real one would be a credential.
    private const string SIGNED = 'https://logs.example.com/actions-results/job-42/logs.txt?sv=2025-01-05&se=2026-12-10T10%3A01%3A00Z&sig=signed-part';

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $apiRequests = [];

    /** @var list<array{string, string, array<string, mixed>}> */
    private array $downloadRequests = [];

    private ResponseInterface $apiAnswer;

    private ResponseInterface $downloadAnswer;

    private RecordedDownloads $downloads;

    public function testTheLogIsAskedForWithTheInstallationTokenAndItsRedirectIsNotFollowed(): void
    {
        iterator_to_array($this->linesOfJob(42));

        self::assertSame(['GET', self::LOGS], array_slice($this->apiRequests[0], 0, 2));
        $headers = $this->apiRequests[0][2]['normalized_headers'];
        self::assertIsArray($headers);
        self::assertSame(['Authorization: Bearer '.self::TOKEN], $headers['authorization'] ?? null);
        self::assertSame(0, $this->apiRequests[0][2]['max_redirects']);
    }

    public function testTheSignedDownloadCarriesNoCredentialsAndIsStreamedUnbufferedWithinTimeLimits(): void
    {
        iterator_to_array($this->linesOfJob(42));

        [$method, $url, $options] = $this->downloadRequests[0];
        self::assertSame(['GET', self::SIGNED], [$method, $url]);
        $headers = $options['normalized_headers'];
        self::assertIsArray($headers);
        self::assertArrayNotHasKey('authorization', $headers);
        self::assertStringNotContainsString(self::TOKEN, serialize($options));
        self::assertSame([false, 0, 10.0, 60.0], [$options['buffer'], $options['max_redirects'], $options['timeout'], $options['max_duration']]);
    }

    public function testTheLogIsYieldedAsWholeLinesAcrossChunkBoundariesWithItsLastLineWithoutANewline(): void
    {
        $this->downloadAnswer = new MockResponse(["2026-12-10T10:00:00.1Z one\n2026-12", '-10T10:00:01.2Z two', "\n\nlast"]);

        self::assertSame(['2026-12-10T10:00:00.1Z one', '2026-12-10T10:00:01.2Z two', '', 'last'], iterator_to_array($this->linesOfJob(42), false));
    }

    public function testStoppingAfterTheFirstLineCancelsTheDownloadBeforeTheNextChunkIsRead(): void
    {
        $this->downloadAnswer = new MockResponse(["one\ntwo", "three\n", "four\n"]);

        foreach ($this->linesOfJob(42) as $line) {
            self::assertSame('one', $line);
            break;
        }

        self::assertSame([1, true], [$this->downloads->chunksTaken, $this->downloads->responses[0]->getInfo('canceled')]);
    }

    public function testALogThatIsNeverIteratedStartsNoDownload(): void
    {
        $this->linesOfJob(42);

        self::assertSame([], $this->downloadRequests);
    }

    public function testAFailureOfTheDownloadRequestLeavesTheSignedAddressOutOfTheTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->downloads = new RecordedDownloads(new MockHttpClient(static fn (): never => throw new TransportException('Could not resolve host for '.self::SIGNED)));

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('The download request failed.');
        } catch (ForgeReadFailed $failed) {
            self::assertStringNotContainsString('sig=', $failed->getTraceAsString());
            $own = array_filter($failed->getTrace(), static fn (array $frame): bool => GitHubJobLogs::class === ($frame['class'] ?? null));
            self::assertNotSame([], $own);
            self::assertStringNotContainsString('sig=', print_r(array_column($own, 'args'), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function testARejectedRedirectLeavesTheSignedAddressOutOfTheTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->apiAnswer = $this->redirectTo([self::SIGNED, 'https://other.example.com/logs.txt']);

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('Two locations are ambiguous.');
        } catch (ForgeReadFailed $failed) {
            self::assertStringNotContainsString('sig=', $failed->getTraceAsString());
            $own = array_filter($failed->getTrace(), static fn (array $frame): bool => GitHubJobLogs::class === ($frame['class'] ?? null));
            self::assertNotSame([], $own);
            self::assertStringNotContainsString('sig=', print_r(array_column($own, 'args'), true));
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function testAFailureAfterTheDownloadAnsweredLeavesTheResponseOutOfTheTrace(): void
    {
        $previous = ini_set('zend.exception_ignore_args', '0');
        $this->downloadAnswer = new MockResponse(["one\n", str_repeat('x', GitHubJobLogs::MOST_BYTES)]);

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('The log is larger than the cap.');
        } catch (ForgeReadFailed $failed) {
            $own = array_filter($failed->getTrace(), static fn (array $frame): bool => GitHubJobLogs::class === ($frame['class'] ?? null));
            self::assertNotSame([], $own);
            foreach ($own as $frame) {
                foreach ($frame['args'] ?? [] as $argument) {
                    self::assertNotInstanceOf(ResponseInterface::class, $argument);
                }
            }
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function testALogOfExactlyTheByteCapIsReadWhole(): void
    {
        $this->downloadAnswer = new MockResponse([str_repeat('x', GitHubJobLogs::MOST_BYTES - 1), "\n"]);

        self::assertSame([GitHubJobLogs::MOST_BYTES - 1], array_map(strlen(...), iterator_to_array($this->linesOfJob(42), false)));
    }

    public function testAChunkThatCrossesTheByteCapFailsTheReadAndCancelsTheRestOfTheDownload(): void
    {
        $this->downloadAnswer = new MockResponse(["one\n", str_repeat('x', GitHubJobLogs::MOST_BYTES - 4), "more\n", "after\n", "last\n"]);
        $read = [];

        try {
            foreach ($this->linesOfJob(42) as $line) {
                $read[] = $line;
            }
            self::fail('The log is larger than the cap.');
        } catch (ForgeReadFailed $failed) {
            self::assertStringContainsString('more than', $failed->getMessage());
        }

        self::assertSame([['one'], 3, true], [$read, $this->downloads->chunksTaken, $this->downloads->responses[0]->getInfo('canceled')]);
    }

    /**
     * @return iterable<string, array{list<string>}>
     */
    public static function unsafeLocations(): iterable
    {
        yield 'no location' => [[]];
        yield 'two locations' => [[self::SIGNED, 'https://other.example.com/logs.txt']];
        yield 'plain HTTP' => [['http://logs.example.com/logs.txt']];
        yield 'a relative path' => [['/actions-results/logs.txt']];
        yield 'credentials in the address' => [['https://user:secret@logs.example.com/logs.txt']];
        yield 'no host' => [['https:///logs.txt']];
        yield 'not an address' => [['https://logs.example.com/a b']];
    }

    /**
     * @param list<string> $locations
     */
    #[DataProvider('unsafeLocations')]
    public function testARedirectWithoutOneSafeHttpsLocationFailsBeforeAnyDownload(array $locations): void
    {
        $this->apiAnswer = $this->redirectTo($locations);

        $this->assertReadFails(42, 'no single HTTPS address');
        self::assertSame([], $this->downloadRequests);
    }

    public function testAnAnswerOtherThanARedirectFailsTheReadWithoutADownload(): void
    {
        $this->apiAnswer = new MockResponse('{"message":"Not Found"}', ['http_code' => 404]);

        $this->assertReadFails(42, 'GitHub answered 404');
        self::assertSame([], $this->downloadRequests);
    }

    public function testARefusedTokenFailsTheReadAsRefusedCredentials(): void
    {
        $this->apiAnswer = new MockResponse('{"message":"Bad credentials"}', ['http_code' => 401]);

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('GitHub refused the token.');
        } catch (ForgeReadFailed $failed) {
            self::assertInstanceOf(ForgeCredentialsRefused::class, $failed->getPrevious());
        }
    }

    public function testAnUnreachableLookupFailsTheReadWithoutChainingTheRequestThatHeldTheToken(): void
    {
        $this->apiAnswer = new MockResponse([], ['error' => 'Connection reset']);

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('GitHub could not be reached.');
        } catch (ForgeReadFailed $failed) {
            self::assertSame([true, null], [str_contains($failed->getMessage(), 'could not be reached'), $failed->getPrevious()]);
        }

        self::assertSame([], $this->downloadRequests);
    }

    public function testAJobIdThatIsNotPositiveFailsWithoutARequest(): void
    {
        $this->assertReadFails(0, 'positive job ID');
        self::assertSame([[], []], [$this->apiRequests, $this->downloadRequests]);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function failedDownloadStatuses(): iterable
    {
        yield 'a second redirect' => [302];
        yield 'a refusal' => [403];
        yield 'a server error' => [500];
    }

    #[DataProvider('failedDownloadStatuses')]
    public function testADownloadAnsweredOtherThanOkFailsTheReadWithoutALine(int $status): void
    {
        $this->downloadAnswer = new MockResponse("line\n", ['http_code' => $status, 'response_headers' => ['Location' => 'https://elsewhere.example.com/']]);

        $this->assertReadFails(42, sprintf('answered %d', $status));
        self::assertCount(1, $this->downloadRequests);
    }

    /**
     * @return iterable<string, array{MockResponse}>
     */
    public static function brokenDownloads(): iterable
    {
        yield 'an idle timeout' => [new MockResponse((static function (): Generator {
            yield "one\n";
            yield '';
        })())];
        yield 'a dropped connection' => [new MockResponse([], ['error' => 'Connection reset for '.self::SIGNED])];
    }

    #[DataProvider('brokenDownloads')]
    public function testABrokenDownloadFailsTheReadWithoutNamingTheSignedAddress(MockResponse $answer): void
    {
        $this->downloadAnswer = $answer;

        try {
            iterator_to_array($this->linesOfJob(42));
            self::fail('The download broke off.');
        } catch (ForgeReadFailed $failed) {
            self::assertStringNotContainsString('sig=', $failed->getMessage());
            self::assertStringNotContainsString('logs.example.com', $failed->getMessage());
            self::assertNull($failed->getPrevious());
        }
    }

    protected function setUp(): void
    {
        $this->apiAnswer = $this->redirectTo([self::SIGNED]);
        $this->downloadAnswer = new MockResponse("first\nsecond\n");
        $this->downloads = new RecordedDownloads(new MockHttpClient($this->answerDownload(...)));
    }

    /**
     * @return iterable<string>
     */
    private function linesOfJob(int $job): iterable
    {
        $clock = new MockClock('2026-12-10 10:00:00 UTC');
        $identity = new RecordedInstallation($clock, self::TOKEN)->client();
        $jwt = new AppJwt('12345', AppKey::generate()->private, $clock);
        $tokens = new InstallationTokens(new InstallationTokenMinter($jwt, $identity, new NullLogger()), '678', $clock);
        $expected = ExpectedInstallation::fromSettings('contents:write,pull_requests:write,workflows:write', 'acme/widget,acme/gadget');
        $readings = FreshReadings::at($clock);
        $readBack = new InstallationReadBack(new InstallationReader($jwt, $tokens, new GitHubCalls($identity, $readings, $tokens)), $expected, new NullLogger());
        $api = new MockHttpClient($this->answerApi(...), 'https://api.github.com');

        return new GitHubJobLogs(new GitHubCalls($api, $readings, $tokens), new CheckedInstallationTokens($readBack, $tokens), $this->downloads)->linesOf(new RepositoryAddress('acme', 'widget'), $job);
    }

    /**
     * @param list<string> $locations
     */
    private function redirectTo(array $locations): MockResponse
    {
        return new MockResponse('', ['http_code' => 302, 'response_headers' => array_map(static fn (string $location): string => 'Location: '.$location, $locations)]);
    }

    private function assertReadFails(int $job, string $because): void
    {
        try {
            iterator_to_array($this->linesOfJob($job));
            self::fail('The read should have failed: '.$because);
        } catch (ForgeReadFailed $failed) {
            self::assertStringContainsString($because, $failed->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answerApi(string $method, string $url, array $options): ResponseInterface
    {
        $this->apiRequests[] = [$method, $url, $options];

        return str_contains($url, '/actions/jobs/') ? $this->apiAnswer : throw new LogicException('No recorded answer for '.$url);
    }

    /**
     * @param array<string, mixed> $options
     */
    private function answerDownload(string $method, string $url, array $options): ResponseInterface
    {
        $this->downloadRequests[] = [$method, $url, $options];

        return $this->downloadAnswer;
    }
}
