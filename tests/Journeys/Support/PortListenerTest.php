<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(PortListener::class)]
final class PortListenerTest extends TestCase
{
    private string $proc;

    public function testTheLoopbackValueIsTheAddressInTheByteOrderOfTheMachine(): void
    {
        $expected = "\x01\x00" === pack('S', 1) ? '0100007F' : '7F000001';

        self::assertSame($expected, PortListener::loopback());
    }

    public function testARowListeningOnTheDerivedLoopbackAddressCounts(): void
    {
        $this->table($this->row(PortListener::loopback(), 8080, '0A'));

        self::assertTrue(new PortListener($this->proc)->listensOn(8080));
    }

    public function testARowListeningOnTheWildcardAddressCounts(): void
    {
        $this->table($this->row('00000000', 8080, '0A'));

        self::assertTrue(new PortListener($this->proc)->listensOn(8080));
    }

    public function testAnIpv6RowDoesNotCountAsListeningOnTheIpv4Loopback(): void
    {
        $this->table($this->row('00000000000000000000000001000000', 8080, '0A'));

        self::assertFalse(new PortListener($this->proc)->listensOn(8080));
    }

    public function testARowOnAnotherIpv4AddressDoesNotCount(): void
    {
        $this->table($this->row('0100A8C0', 8080, '0A'));

        self::assertFalse(new PortListener($this->proc)->listensOn(8080));
    }

    public function testAConnectionThatIsNotListeningOrIsOnAnotherPortDoesNotCount(): void
    {
        $this->table($this->row(PortListener::loopback(), 8080, '01').$this->row(PortListener::loopback(), 9090, '0A'));

        self::assertFalse(new PortListener($this->proc)->listensOn(8080));
    }

    public function testAMissingTableMeansNothingListens(): void
    {
        self::assertFalse(new PortListener($this->proc)->listensOn(8080));
    }

    protected function setUp(): void
    {
        $this->proc = sys_get_temp_dir().'/proc-'.bin2hex(random_bytes(4));
        mkdir($this->proc.'/net', recursive: true);
    }

    protected function tearDown(): void
    {
        @unlink($this->proc.'/net/tcp');
        @rmdir($this->proc.'/net');
        @rmdir($this->proc);
    }

    private function row(string $address, int $port, string $state): string
    {
        return sprintf("   0: %s:%04X 00000000:0000 %s 00000000:00000000 00:00000000 00000000  1000        0 12345 1 0000000000000000 100 0 0 10 0\n", $address, $port, $state);
    }

    private function table(string $rows): void
    {
        file_put_contents($this->proc.'/net/tcp', "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode\n".$rows);
    }
}
