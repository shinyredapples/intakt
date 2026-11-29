<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;

#[CoversClass(PortListener::class)]
final class PortListenerTest extends TestCase
{
    private const int PORT = 3307;

    private const int PID = 4242;

    private const int PARENT = 4241;

    private ?string $scratch = null;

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
        $proc = $this->proc(['00000000000000000000000001000000'], self::PORT);

        self::assertNull(new PortListener($proc)->boundBy(self::PORT, self::PID, self::PARENT));
    }

    public function testAWildcardIpv4ListenerIsNotListeningOnTheIpv4LoopbackItself(): void
    {
        $proc = $this->proc(['00000000'], self::PORT);

        self::assertNull(new PortListener($proc)->boundBy(self::PORT, self::PID, self::PARENT));
    }

    public function testAListenerOnTheLoopbackInTheHostsByteOrderIsBoundByTheProcessHoldingIt(): void
    {
        $littleEndian = 1 === (unpack('S', "\x01\x00") ?: [1 => 0])[1];
        $proc = $this->proc([$littleEndian ? '0100007F' : '7F000001'], self::PORT);

        self::assertTrue(new PortListener($proc)->boundBy(self::PORT, self::PID, self::PARENT));
    }

    public function testAListenerOnTheLoopbackInTheOtherByteOrderIsNotListeningOnTheLoopback(): void
    {
        $littleEndian = 1 === (unpack('S', "\x01\x00") ?: [1 => 0])[1];
        $proc = $this->proc([$littleEndian ? '7F000001' : '0100007F'], self::PORT);

        self::assertNull(new PortListener($proc)->boundBy(self::PORT, self::PID, self::PARENT));
    }

    public function testWithoutReadableTablesNoPortIsListenedOn(): void
    {
        self::assertNull(new PortListener(__DIR__.'/missing-proc')->boundBy(80, posix_getpid(), 1));
    }

    protected function tearDown(): void
    {
        if (null !== $this->scratch) {
            new Filesystem()->remove($this->scratch);
        }
    }

    // A /proc root whose socket tables hold one listening row per address (an IPv4 address in net/tcp, an IPv6 one in net/tcp6, as the kernel splits them), each with its own inode, and whose process PID holds every one of those sockets while PARENT holds none.
    /**
     * @param list<string> $addresses
     */
    private function proc(array $addresses, int $port): string
    {
        $this->scratch = $proc = sys_get_temp_dir().'/intakt-port-listener-'.bin2hex(random_bytes(6));
        $files = new Filesystem();
        $header = '  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode';
        $tables = ['tcp' => [$header], 'tcp6' => [$header]];
        $files->mkdir([$proc.'/'.self::PID.'/fd', $proc.'/'.self::PARENT.'/fd']);

        foreach ($addresses as $slot => $address) {
            $inode = (string) (101297 + $slot);
            $wildcard = str_repeat('0', strlen($address));
            $tables[8 === strlen($address) ? 'tcp' : 'tcp6'][] = sprintf('%4d: %s:%04X %s:0000 0A 00000000:00000000 00:00000000 00000000   999        0 %s 1 00000000fc023610 100 0 0 10 0', $slot, $address, $port, $wildcard, $inode);
            $files->symlink('socket:['.$inode.']', $proc.'/'.self::PID.'/fd/'.(3 + $slot));
        }

        foreach ($tables as $name => $lines) {
            $files->dumpFile($proc.'/net/'.$name, implode("\n", $lines)."\n");
        }

        return $proc;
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
