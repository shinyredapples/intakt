<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Lanes\Domain;

use Intakt\Core\Lanes\Domain\TransientCiFailure;
use Intakt\Plugin\Forge\Contract\FailedCiRun;
use Intakt\Plugin\Forge\Contract\FailedJobsResult;
use Intakt\Plugin\Forge\Contract\RedactedCiExcerpt;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(TransientCiFailure::class)]
#[UsesClass(FailedJobsResult::class)]
#[UsesClass(FailedCiRun::class)]
#[UsesClass(RedactedCiExcerpt::class)]
final class TransientCiFailureTest extends TestCase
{
    /**
     * @return iterable<string, array{string, TransientCiFailure}>
     */
    public static function transientLogs(): iterable
    {
        yield 'a registry and the forge that do not resolve' => ['name-resolution.log', TransientCiFailure::NameResolution];
        yield 'a registry that times out' => ['registry-timeout.log', TransientCiFailure::ConnectionLost];
        yield 'the forge resetting the connection' => ['forge-reset.log', TransientCiFailure::ConnectionLost];
        yield 'a registry answering 503' => ['registry-server-error.log', TransientCiFailure::RegistryServerError];
        yield 'a runner that shut down' => ['runner-shutdown.log', TransientCiFailure::RunnerLost];
        yield 'a runner that lost the server' => ['runner-lost.log', TransientCiFailure::RunnerLost];
    }

    #[DataProvider('transientLogs')]
    public function testARecordedTransientLogIsNamedByItsSignature(string $log, TransientCiFailure $signature): void
    {
        self::assertSame($signature, TransientCiFailure::of($this->failedWith($log)));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function projectLogs(): iterable
    {
        yield 'a test finding that prints a network error' => ['test-finding-with-network-text.log'];
        yield 'a gate finding that prints a network error' => ['gate-finding.log'];
        yield 'a crash the list does not name' => ['unknown-crash.log'];
        yield 'the project\'s own services out of reach' => ['own-service-unreachable.log'];
    }

    #[DataProvider('projectLogs')]
    public function testARecordedLogOfTheProjectsOwnFailureIsNotTransient(string $log): void
    {
        self::assertNull(TransientCiFailure::of($this->failedWith($log)));
    }

    public function testAFailureWithoutAnExcerptIsNotTransient(): void
    {
        self::assertNull(TransientCiFailure::of(new FailedJobsResult(1, null, [new FailedCiRun('701', 1)])));
    }

    public function testATransientLogBesideAFailedJobItDoesNotShowIsNotTransient(): void
    {
        $excerpt = $this->failedWith('runner-lost.log')->excerpt;

        self::assertNull(TransientCiFailure::of(new FailedJobsResult(2, $excerpt, [new FailedCiRun('701', 1)])));
    }

    public function testATransientLogWithoutTheRunItCameFromIsNotTransient(): void
    {
        $excerpt = $this->failedWith('runner-lost.log')->excerpt;

        self::assertNull(TransientCiFailure::of(new FailedJobsResult(1, $excerpt)));
    }

    public function testARegistryNameInsideAnotherHostNameIsNoRegistry(): void
    {
        $excerpt = new RedactedCiExcerpt('Install', 'curl: (6) Could not resolve host: mirror.github.com.example');

        self::assertNull(TransientCiFailure::of(new FailedJobsResult(1, $excerpt, [new FailedCiRun('701', 1)])));
    }

    private function failedWith(string $log): FailedJobsResult
    {
        $text = file_get_contents(__DIR__.'/recorded-ci/'.$log);
        self::assertIsString($text);

        return new FailedJobsResult(1, new RedactedCiExcerpt('Install', rtrim($text)), [new FailedCiRun('701', 1)]);
    }
}
