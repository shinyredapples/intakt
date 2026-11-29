<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

#[CoversClass(PortListener::class)]
final class PortListenerTest extends TestCase
{
    public function testAPortAChildListensOnItselfIsBoundByIt(): void
    {
        $child = new Process([PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:0"); echo stream_socket_get_name($s, false), "\n"; sleep(5);']);
        $child->start();
        $child->waitUntil(static fn (string $type, string $output): bool => str_contains($output, "\n"));
        $port = (int) array_last(explode(':', trim($child->getOutput())));

        try {
            self::assertTrue(new PortListener()->boundBy($port, (int) $child->getPid(), posix_getpid()));
        } finally {
            $child->stop(0);
        }
    }

    public function testAPortThisProcessListensOnIsNotBoundByAChildThatInheritedTheSocket(): void
    {
        [$socket, $port] = $this->listening();
        $child = new Process(['sleep', '5']);
        $child->start();

        try {
            self::assertFalse(new PortListener()->boundBy($port, (int) $child->getPid(), posix_getpid()));
        } finally {
            $child->stop(0);
            fclose($socket);
        }
    }

    public function testAPortAnotherProcessListensOnIsNotBoundByAProcessWithoutTheSocket(): void
    {
        [$socket, $port] = $this->listening();

        try {
            self::assertFalse(new PortListener()->boundBy($port, 1, posix_getpid()));
        } finally {
            fclose($socket);
        }
    }

    public function testAPortNobodyListensOnIsBoundByNoProcess(): void
    {
        [$socket, $port] = $this->listening();
        fclose($socket);

        self::assertNull(new PortListener()->boundBy($port, posix_getpid(), 1));
    }

    public function testAnIpv6LoopbackListenerOnTheSamePortNumberIsNotListeningOnTheIpv4Loopback(): void
    {
        $socket = stream_socket_server('tcp://[::1]:0');
        self::assertNotFalse($socket, 'This test needs the IPv6 loopback.');
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)));

        try {
            self::assertNull(new PortListener()->boundBy($port, 1, posix_getpid()));
        } finally {
            fclose($socket);
        }
    }

    public function testAWildcardIpv4ListenerIsNotListeningOnTheIpv4LoopbackItself(): void
    {
        $socket = stream_socket_server('tcp://0.0.0.0:0');
        self::assertNotFalse($socket);
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)));

        try {
            self::assertNull(new PortListener()->boundBy($port, 1, posix_getpid()));
        } finally {
            fclose($socket);
        }
    }

    public function testWithoutReadableTablesNoPortIsListenedOn(): void
    {
        self::assertNull(new PortListener(__DIR__.'/missing-proc')->boundBy(80, posix_getpid(), 1));
    }

    /**
     * @return array{resource, int}
     */
    private function listening(): array
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($socket);

        return [$socket, (int) array_last(explode(':', (string) stream_socket_get_name($socket, false)))];
    }
}
