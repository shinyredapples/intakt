<?php

declare(strict_types=1);

namespace Intakt\Tests\Core\Job;

use Intakt\Core\Job\Infrastructure\DockerEngine;
use Intakt\Core\Job\Infrastructure\EgressProxyImage;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Lock\LockFactory;
use Symfony\Component\Lock\Store\InMemoryStore;

// Kept here, because five tests need a proxy image without being about it.
final readonly class ShippedEgressProxyImage
{
    public const string SOURCES = __DIR__.'/../../../docker/egress-proxy';

    public static function on(DockerEngine $engine): EgressProxyImage
    {
        return new EgressProxyImage($engine, new LockFactory(new InMemoryStore()), new MockClock(), 'intakt-egress-proxy', self::SOURCES);
    }
}
