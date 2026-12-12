<?php

declare(strict_types=1);

namespace Intakt\Core\Job\Infrastructure;

use Intakt\Core\Job\Contract\DockerEngineFailed;
use Intakt\Core\Job\Contract\JobServices;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Filesystem\Exception\IOExceptionInterface;
use Symfony\Component\Filesystem\Filesystem;

// Kept in a file beside the install's database and made on first use, so the id outlives an update and a new container as the database does, and no setting can give two installs the same one.
final readonly class JobInstall
{
    private const string ID = '/^[0-9a-f]{32}$/D';

    public function __construct(
        #[Autowire(param: JobServices::INSTALL_ID_FILE)]
        private string $file,
    ) {
    }

    public function labels(): InstallLabels
    {
        return new InstallLabels($this->id());
    }

    public function id(): string
    {
        if (!file_exists($this->file)) {
            $this->create();
        }

        return $this->stored();
    }

    // Written aside and linked into place, because a link never replaces a file: of two first starts at once only one id lands, and both read that one.
    private function create(): void
    {
        $files = new Filesystem();
        $draft = sprintf('%s/.%s-%s', dirname($this->file), basename($this->file), bin2hex(random_bytes(8)));

        try {
            $files->dumpFile($draft, bin2hex(random_bytes(16)));
            $this->linkOnce($draft);
        } catch (IOExceptionInterface $failure) {
            throw DockerEngineFailed::installUnknown($this->file, $failure->getMessage());
        } finally {
            $files->remove($draft);
        }
    }

    // A failed link is not reported here, because the read after it tells a lost race (an id is there) from a real failure (none is).
    private function linkOnce(string $draft): void
    {
        set_error_handler(static fn (): bool => true);

        try {
            link($draft, $this->file);
        } finally {
            restore_error_handler();
        }
    }

    // Refused rather than replaced, because a new id would turn every resource this install left behind into another install's, which no sweep removes.
    private function stored(): string
    {
        set_error_handler(static fn (): bool => true);

        try {
            $id = file_get_contents($this->file);
        } finally {
            restore_error_handler();
        }

        if (!is_string($id) || 1 !== preg_match(self::ID, $id)) {
            throw DockerEngineFailed::installUnknown($this->file, 'it is not readable or holds no install id of 32 lowercase hexadecimal digits');
        }

        return $id;
    }
}
