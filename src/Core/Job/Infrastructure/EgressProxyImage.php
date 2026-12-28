<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use BadMethodCallException;
use Closure;
use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobServices;
use PharException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Lock\Exception\ExceptionInterface;
use Symfony\Component\Lock\LockFactory;
use UnexpectedValueException;

// Tagged with the digest of the release's own sources and built from them when the engine lacks it, because an image built by hand under a fixed name stayed in use after an update and stopped every review (#6051).
final readonly class EgressProxyImage
{
    private const float POLL_SECONDS = 1.0;
    // Short, because the board asks on every load and an engine that hangs must not hang the page.
    private const float LOOK_SECONDS = 3.0;

    public function __construct(
        private DockerEngine $engine,
        private LockFactory $locks,
        private ClockInterface $clock,
        #[Autowire(param: JobServices::EGRESS_PROXY_IMAGE)]
        private string $name,
        #[Autowire('%kernel.project_dir%/docker/egress-proxy')]
        private string $directory,
    ) {
    }

    public function ready(): string
    {
        $sources = EgressProxySources::in($this->directory);
        $image = $this->nameOf($sources);

        try {
            if (!$this->engine->hasImage($image)) {
                $this->buildOnce($image, $sources);
            }
        } catch (ExceptionInterface $failure) {
            throw DockerEngineFailed::proxyImageNotBuilt($image, $failure->getMessage());
        }

        return $image;
    }

    // Only looks, for a caller that must neither build nor wait; the image's name when the engine lacks it, null when it is there.
    public function missing(): ?string
    {
        $image = $this->nameOf(EgressProxySources::in($this->directory));

        return $this->engine->hasImage($image, self::LOOK_SECONDS) ? null : $image;
    }

    private function nameOf(EgressProxySources $sources): string
    {
        return $this->name.':'.$sources->digest();
    }

    // One build at a time, because the first jobs after an update start together; tried again in pauses instead of a blocking wait, because a worker's keepalive signal would break that off. The wait ends with the other build, or with its process.
    private function buildOnce(string $image, EgressProxySources $sources): void
    {
        $lock = $this->locks->createLock('intakt-image-'.$image, ttl: null);

        while (!$lock->acquire()) {
            $this->clock->sleep(self::POLL_SECONDS);
        }

        try {
            if (!$this->engine->hasImage($image)) {
                $this->build($image, $sources);
            }
        } finally {
            $lock->release();
        }
    }

    // All three of PharData, because its constructor and its writes throw exceptions of different kinds.
    private function build(string $image, EgressProxySources $sources): void
    {
        try {
            $build = $this->engine->build($this->upload($sources->tar()), $image, 'Dockerfile');
        } catch (DockerEngineFailed|IOExceptionInterface|PharException|UnexpectedValueException|BadMethodCallException $failure) {
            throw DockerEngineFailed::proxyImageNotBuilt($image, $failure->getMessage());
        }

        if (null !== $build->error) {
            throw DockerEngineFailed::proxyImageNotBuilt($image, $build->error, $build->output);
        }
    }

    /**
     * @return Closure(int): string
     */
    private function upload(string $tar): Closure
    {
        return static function (int $size) use (&$tar): string {
            $chunk = substr($tar, 0, $size);
            $tar = substr($tar, $size);

            return $chunk;
        };
    }
}
