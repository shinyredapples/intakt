<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use PharData;
use Symfony\Component\DependencyInjection\Attribute\Exclude;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Finder\Exception\AccessDeniedException;
use Symfony\Component\Finder\Exception\DirectoryNotFoundException;
use Symfony\Component\Finder\Finder;

// Read once, so the name of an image and the files it is built from can never be of two releases.
#[Exclude]
final readonly class EgressProxySources
{
    /**
     * @param non-empty-array<string, string> $files
     */
    private function __construct(private array $files)
    {
    }

    public static function in(string $directory): self
    {
        try {
            $files = self::filesIn($directory);
        } catch (DirectoryNotFoundException|AccessDeniedException|IOExceptionInterface $failure) {
            throw DockerEngineFailed::proxySourcesUnreadable($directory, $failure->getMessage());
        }

        return new self([] === $files ? throw DockerEngineFailed::proxySourcesUnreadable($directory, 'it holds no files') : $files);
    }

    // Over the serialized files, because that form puts a length before each name and content, so no two sets of files read the same.
    public function digest(): string
    {
        return hash('sha256', serialize($this->files));
    }

    // Through a file, because PharData writes a tar nowhere else.
    public function tar(): string
    {
        $filesystem = new Filesystem();
        $folder = sys_get_temp_dir().'/intakt-egress-proxy-'.bin2hex(random_bytes(8));
        $filesystem->mkdir($folder, 0o700);

        try {
            $tar = new PharData($folder.'/context.tar');

            foreach ($this->files as $name => $contents) {
                $tar->addFromString($name, $contents);
            }

            return $filesystem->readFile($folder.'/context.tar');
        } finally {
            $filesystem->remove($folder);
        }
    }

    /**
     * @return array<string, string>
     */
    // Every file of the folder instead of a list, because a list would miss a source a later release adds; sorted, because a file system returns them in any order.
    private static function filesIn(string $directory): array
    {
        $files = [];

        foreach (Finder::create()->files()->ignoreDotFiles(false)->in($directory) as $file) {
            $files[$file->getRelativePathname()] = new Filesystem()->readFile($file->getPathname());
        }

        ksort($files, SORT_STRING);

        return $files;
    }
}
