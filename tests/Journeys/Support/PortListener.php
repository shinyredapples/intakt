<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

// Reads Linux's /proc/net/tcp to tell whether something listens on a loopback port, which an open connection alone cannot tell from another process that happens to answer.
final readonly class PortListener
{
    private const string ADDRESS = '127.0.0.1';
    private const string WILDCARD = '00000000';
    private const string LISTEN = '0A';

    public function __construct(
        private string $proc = '/proc',
    ) {
    }

    // The table prints an IPv4 address as its 32-bit value in the machine's byte order, so the same text is derived rather than typed.
    public static function loopback(): string
    {
        $packed = (string) inet_pton(self::ADDRESS);

        $value = unpack('L', $packed)[1] ?? 0;

        return sprintf('%08X', is_int($value) ? $value : 0);
    }

    public function listensOn(int $port): bool
    {
        $table = @file($this->proc.'/net/tcp', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        foreach (false === $table ? [] : $table as $row) {
            $fields = preg_split('/\s+/', trim($row));
            $fields = false === $fields ? [] : $fields;
            [$address, $listeningPort] = explode(':', $fields[1] ?? ':') + [1 => ''];

            // An IPv6 row has a longer address, so it never matches here.
            if (self::LISTEN === ($fields[3] ?? '') && $listeningPort === sprintf('%04X', $port) && in_array($address, [self::loopback(), self::WILDCARD], true)) {
                return true;
            }
        }

        return false;
    }
}
