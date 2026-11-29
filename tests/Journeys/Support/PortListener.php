<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// Who listens on a local TCP port, read from Linux's /proc (the socket's inode in net/tcp and net/tcp6, then the process's open files), so a journey can tell its own server from another program that holds the port.
final readonly class PortListener
{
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
        $inodes = [];

        foreach (['tcp', 'tcp6'] as $table) {
            // Silenced, because a system without IPv6 has no tcp6 table.
            $lines = @file($this->proc.'/net/'.$table, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

            foreach (array_slice(false === $lines ? [] : $lines, 1) as $line) {
                $fields = preg_split('/\s+/', trim($line));
                $local = is_array($fields) ? explode(':', $fields[1] ?? '') : [];

                if (2 === count($local) && hexdec($local[1]) === $port && self::LISTEN === ($fields[3] ?? '') && isset($fields[9])) {
                    $inodes[] = $fields[9];
                }
            }
        }

        return $inodes;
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
