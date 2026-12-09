<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\BuildJobImage;

// A project's own Dockerfile need not hold the CLIs, git or curl a review job runs, so they are added after its last stage, which is the image built.
final readonly class ReviewDockerfile
{
    // A file of Intakt's own beside the project's files, so the project's Dockerfile is sent as it is committed.
    public const string PATH = '.intakt-review.Dockerfile';
    // BuildKit's directive pattern with its known names, because a value with spaces (`# check=skip=all; error=true`) is a directive and the scan must go on past it, while another name is a comment that ends the directives.
    private const string DIRECTIVE = '/^#\s*(syntax|escape|check)\s*=\s*(.+?)\s*$/i';
    // Docker's parser continues a line on a backslash that stands alone or follows another character than a backslash, so an escaped backslash ends the line.
    private const string CONTINUATION = '/(?:^|[^\\\\])\\\\$/';
    private const string BYTE_ORDER_MARK = "\u{FEFF}";
    private const string COMPOSER_FOLDER = '/usr/local/lib/intakt/bin';

    /**
     * @throws JobImageNotBuilt
     */
    public static function after(string $dockerfile): string
    {
        self::refuseAnotherEscape($dockerfile);
        self::refuseAnOpenContinuation($dockerfile);

        // As root, because the project's Dockerfile may end as another user, who could not install packages.
        return implode("\n", [rtrim($dockerfile), '', '# Added by Intakt for a review job.', 'USER root', ...self::composerSteps(), ...JobTools::steps(), ...JobTools::withoutFileCapabilities(), '']);
    }

    // The added steps continue their lines with a backslash, which another escape character would turn into part of the command.
    private static function refuseAnotherEscape(string $dockerfile): void
    {
        // Docker strips a byte order mark before it reads the directives, so the scan does too.
        $withoutMark = str_starts_with($dockerfile, self::BYTE_ORDER_MARK) ? substr($dockerfile, strlen(self::BYTE_ORDER_MARK)) : $dockerfile;

        foreach (explode("\n", $withoutMark) as $line) {
            if (1 !== preg_match(self::DIRECTIVE, trim($line), $directive)) {
                return;
            }

            if ('escape' === strtolower($directive[1]) && '\\' !== $directive[2]) {
                throw JobImageNotBuilt::notExtendable(sprintf('it sets the escape character to "%s"', $directive[2]));
            }
        }
    }

    // Docker skips blank and comment lines inside a continued line, so the added steps would join the last instruction.
    private static function refuseAnOpenContinuation(string $dockerfile): void
    {
        $instructions = array_filter(explode("\n", $dockerfile), static fn (string $line): bool => '' !== trim($line) && !str_starts_with(ltrim($line), '#'));

        if (1 === preg_match(self::CONTINUATION, rtrim((string) array_last($instructions)))) {
            throw JobImageNotBuilt::notExtendable('its last line continues on a next line');
        }
    }

    /**
     * @return list<string>
     */
    // A head boots in this image and runs composer install, but a project's last stage may lack Composer (Intakt's own copies it only into a build stage); last on PATH, so a Composer of the project's own still wins.
    private static function composerSteps(): array
    {
        return [
            sprintf('COPY --from=%s /usr/bin/composer %s/composer', GeneratedDockerfile::COMPOSER, self::COMPOSER_FOLDER),
            sprintf('ENV PATH="$PATH:%s"', self::COMPOSER_FOLDER),
        ];
    }
}
