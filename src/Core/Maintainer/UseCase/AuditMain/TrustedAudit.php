<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\UseCase\AuditMain;

use Intakt\Core\Maintainer\Domain\FailingAudit;
use Intakt\Core\Maintainer\Domain\MainAudit;
use Intakt\Core\Maintainer\Domain\UnknownCause;
use Intakt\Core\Maintainer\Infrastructure\ComposerAudit;
use Intakt\Plugin\Forge\Contract\FileContent;
use Intakt\Plugin\Forge\Contract\FilesAtCommit;
use Intakt\Plugin\Forge\Contract\ForgeRateLimited;
use Intakt\Plugin\Forge\Contract\ForgeReadFailed;

// The files come from the forge at main's pinned commit, because the watched clone may stand on an older main.
final readonly class TrustedAudit
{
    private const string MANIFEST = 'composer.json';
    private const string LOCK = 'composer.lock';

    public function __construct(
        private FilesAtCommit $files,
        private ComposerAudit $composer,
    ) {
    }

    public function of(FailingAudit $failing): MainAudit
    {
        try {
            $manifest = $this->files->fileAt($failing->project, $failing->main, self::MANIFEST);
            $lock = $this->files->fileAt($failing->project, $failing->main, self::LOCK);
        } catch (ForgeReadFailed|ForgeRateLimited $failure) {
            return MainAudit::unknown(UnknownCause::FilesUnreadable, $failure->getMessage());
        }

        return $manifest instanceof FileContent && $lock instanceof FileContent
            ? $this->composer->of($manifest->content, $lock->content)
            : MainAudit::unknown(UnknownCause::FilesUnreadable, sprintf('Main holds no %s.', $manifest instanceof FileContent ? self::LOCK : self::MANIFEST));
    }
}
