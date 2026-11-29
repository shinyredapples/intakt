<?php

declare(strict_types=1);

namespace Intakt\Tests\Journeys\Support;

use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ReviewServer::class)]
#[UsesClass(ReviewServerExited::class)]
final class ReviewServerTest extends TestCase
{
    public function testADashboardWhosePortAnotherProgramHoldsThrowsWithItsErrorOutput(): void
    {
        // Listening and accepting, so the port is open to a connect although the dashboard never took it.
        $taken = stream_socket_server('tcp://127.0.0.1:0');
        self::assertNotFalse($taken);
        $port = (int) array_last(explode(':', (string) stream_socket_get_name($taken, false)));

        try {
            $this->expectException(ReviewServerExited::class);
            $this->expectExceptionMessageMatches('/port '.$port.' exited before it answered: .*Address already in use/');

            ReviewServer::startOn($port);
        } finally {
            fclose($taken);
        }
    }
}
