<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// Who listens on a TCP port of the IPv4 loopback address, read from Linux's /proc (the socket's inode in net/tcp, then the process's open files), so a journey can tell its own server from another program that holds the address it binds.
final readonly class PortListener
{
    public const string ADDRESS = '127.0.0.1';

    // "0A", because that is how /proc/net/tcp spells a listening socket.
    private const string LISTEN = '0A';

    public function __construct(
        private string $proc = '/proc',
    ) {
    }

    // Null while nothing listens on the port, true when one of the listening sockets is open in the process but not in its parent, false otherwise; not in the parent, because a child inherits its parent's open sockets, so a socket both hold is one the parent opened, not one the child bound.
    public function boundBy(int $port, int $pid, int $parent): ?bool
    {
        $sockets = $this->listeningOn($port);

        if ([] === $sockets) {
            return null;
        }

        return [] !== array_diff(array_intersect($sockets, $this->socketsOf($pid)), $this->socketsOf($parent));
    }

    /**
     * @return list<string>
     */
    private function listeningOn(int $port): array
    {
        // Silenced, because a system without /proc has no table, which reads as nothing listening.
        $lines = @file($this->proc.'/net/tcp', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        $inodes = array_map(fn (string $line): ?string => $this->listeningInode($line, $port), array_slice(false === $lines ? [] : $lines, 1));

        return array_values(array_filter($inodes, is_string(...)));
    }

    // By column position (local address, state, inode), because the table's header names do not line up with its value columns.
    private function listeningInode(string $line, int $port): ?string
    {
        $fields = preg_split('/\s+/', trim($line));
        $local = explode(':', is_array($fields) ? $fields[1] ?? '' : '');
        $listens = 2 === count($local) && $this->loopback() === $local[0] && hexdec($local[1]) === $port && self::LISTEN === ($fields[3] ?? '');

        return $listens ? $fields[9] ?? null : null;
    }

    // ADDRESS as /proc/net/tcp spells it: its network-order bytes read as a native 32-bit integer, so derived in the host's byte order rather than typed for one; only a socket on that exact address is one the journey's server could have bound, because one on the same port number of another address (the IPv6 loopback, a wildcard) is not, and a program on such an address that keeps the server from binding makes its process exit instead.
    private function loopback(): string
    {
        $native = unpack('L', (string) inet_pton(self::ADDRESS));

        return sprintf('%08X', is_array($native) && is_int($native[1] ?? null) ? $native[1] : 0);
    }

    /**
     * @return list<string>
     */
    private function socketsOf(int $pid): array
    {
        $directory = $this->proc.'/'.$pid.'/fd';
        // Silenced, because a process that ended between two reads holds no socket, which is an answer, not an error.
        $files = @scandir($directory);
        $sockets = [];

        foreach (false === $files ? [] : $files as $file) {
            $target = @readlink($directory.'/'.$file);

            if (false !== $target && 1 === preg_match('/^socket:\[(\d+)]$/', $target, $match)) {
                $sockets[] = $match[1];
            }
        }

        return $sockets;
    }
}
