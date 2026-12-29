<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Infrastructure;

use Intakt\Core\Maintainer\Domain\Advisory;
use Intakt\Core\Maintainer\Domain\MainAudit;
use Intakt\Core\Maintainer\Domain\UnknownCause;
use JsonException;
use Psr\Log\LoggerInterface;
use stdClass;
use Symfony\Component\Filesystem\Exception\IOException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Exception\ExceptionInterface;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

// Composer in a scratch folder that holds only the two files, without plugins, scripts, a cache or this install's logins, because the files are the project's and nothing they name may run or read a secret.
final readonly class ComposerAudit
{
    // Abandoned packages are left out, because they fail the gate without being an advisory.
    private const array COMMAND = ['composer', 'audit', '--locked', '--abandoned=ignore', '--format=json', '--no-interaction', '--no-plugins', '--no-scripts', '--no-cache'];
    // An allowlist, because every other variable of this process may hold a token (COMPOSER_AUTH) or change what Composer reads.
    private const array INHERITED_VARIABLES = ['PATH', 'LANG', 'LC_ALL', 'TZ', 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'http_proxy', 'https_proxy', 'no_proxy'];
    // Printable ASCII without a space, because a repository the project names chooses these texts and they are stored and shown.
    private const string NAME = '/^[\x21-\x7e]{1,200}\z/';
    private const int DETAIL_BYTES = 500;

    // The limit is short, because the watcher's tick waits for the audit and one takes a few seconds.
    public function __construct(
        private Filesystem $filesystem,
        private LoggerInterface $logger,
        private float $seconds = 60.0,
    ) {
    }

    public function of(string $manifest, string $lock): MainAudit
    {
        try {
            return $this->auditedInScratch($this->withoutHidingSettings($manifest), $lock);
        } catch (JsonException $failure) {
            return MainAudit::unknown(UnknownCause::FilesUnreadable, 'Main\'s composer.json is not a JSON object that can be written back: '.$failure->getMessage());
        }
    }

    // Read as objects, because an empty one would come back as a list. A manifest that cannot be read this way is never handed on as it is, because Composer reads some of them and would apply their settings.
    /**
     * @throws JsonException
     */
    private function withoutHidingSettings(string $manifest): string
    {
        $settings = json_decode($manifest, flags: JSON_THROW_ON_ERROR);

        if (!$settings instanceof stdClass) {
            throw new JsonException('it holds no object');
        }

        if (($settings->config ?? null) instanceof stdClass) {
            // Both sections, because each can ignore advisories by id, package or severity, and the audit would then call main clean.
            unset($settings->config->audit, $settings->config->policy);
        }

        return json_encode($settings, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    private function auditedInScratch(string $manifest, string $lock): MainAudit
    {
        $folder = sys_get_temp_dir().'/intakt-main-audit-'.bin2hex(random_bytes(8));

        try {
            $this->filesystem->mkdir([$folder, $folder.'/project', $folder.'/home'], 0o700);
            $this->filesystem->dumpFile($folder.'/project/composer.json', $manifest);
            $this->filesystem->dumpFile($folder.'/project/composer.lock', $lock);

            return $this->auditedIn($folder);
        } catch (IOException $failure) {
            return MainAudit::unknown(UnknownCause::ComposerNotRun, $failure->getMessage());
        } finally {
            $this->removed($folder);
        }
    }

    private function auditedIn(string $folder): MainAudit
    {
        $composer = new Process(self::COMMAND, $folder.'/project', $this->environment($folder.'/home'), timeout: $this->seconds);

        try {
            $composer->run();
        } catch (ProcessTimedOutException $late) {
            return MainAudit::unknown(UnknownCause::TimedOut, $late->getMessage());
        } catch (ExceptionInterface $failure) {
            return MainAudit::unknown(UnknownCause::ComposerNotRun, $failure->getMessage());
        }

        // Not judged by the exit code alone, because Composer also exits with a failure when it found advisories; the shell's codes for a command it cannot execute or find are no answer of Composer's.
        return in_array($composer->getExitCode(), [126, 127], true)
            ? MainAudit::unknown(UnknownCause::ComposerNotRun, $this->endOf($composer))
            : $this->read($composer);
    }

    /**
     * @return array<string, string|false>
     */
    private function environment(string $home): array
    {
        $inherited = array_diff(array_map(strval(...), array_keys([...getenv(), ...$_ENV])), self::INHERITED_VARIABLES);

        // A root version, because Composer would otherwise start git to guess one.
        return [...array_fill_keys($inherited, false), 'HOME' => $home, 'COMPOSER_HOME' => $home, 'COMPOSER_ROOT_VERSION' => '1.0.0'];
    }

    // The end alone, because Composer names its failure last.
    private function endOf(Process $composer): string
    {
        return sprintf('Composer exited with %d: %s', $composer->getExitCode(), substr(trim($composer->getErrorOutput()), -self::DETAIL_BYTES));
    }

    private function read(Process $composer): MainAudit
    {
        $report = json_decode($composer->getOutput(), true);

        if (!is_array($report) || !is_array($report['advisories'] ?? null)) {
            return MainAudit::unknown(UnknownCause::NoValidReport, $this->endOf($composer));
        }

        // Unknown also with advisories in the report, because the repository that did not answer may hold more.
        if ([] !== ($report['unreachable-repositories'] ?? [])) {
            return MainAudit::unknown(UnknownCause::RepositoryUnreachable, $this->endOf($composer));
        }

        $advisories = $this->advisoriesIn($report['advisories']);

        return null === $advisories ? MainAudit::unknown(UnknownCause::NoValidReport, 'Composer listed an advisory without a readable id or package.') : MainAudit::found(...$advisories);
    }

    // Null when one entry cannot be read, because a finding that leaves one out would read as complete.
    /**
     * @param array<mixed> $byPackage
     *
     * @return ?list<Advisory>
     */
    private function advisoriesIn(array $byPackage): ?array
    {
        $listed = [];

        foreach ($byPackage as $package => $entries) {
            $listed = [...$listed, ...array_map(fn (mixed $entry): ?Advisory => $this->advisoryOf($package, $entry), is_array($entries) ? array_values($entries) : [null])];
        }

        $readable = array_values(array_filter($listed, static fn (?Advisory $advisory): bool => $advisory instanceof Advisory));

        return count($readable) === count($listed) ? $readable : null;
    }

    private function advisoryOf(int|string $package, mixed $entry): ?Advisory
    {
        $id = is_array($entry) ? ($entry['advisoryId'] ?? null) : null;

        return $this->isName($id) && $this->isName($package) ? new Advisory($id, $package) : null;
    }

    /**
     * @phpstan-assert-if-true string $name
     */
    private function isName(mixed $name): bool
    {
        return is_string($name) && 1 === preg_match(self::NAME, $name);
    }

    // Logged instead of thrown, because the audit is already answered and a folder left behind changes neither that nor the watcher's tick.
    private function removed(string $folder): void
    {
        try {
            $this->filesystem->remove($folder);
        } catch (IOException $failure) {
            $this->logger->warning('The scratch folder of an audit of main could not be removed: {folder}', ['folder' => $folder, 'exception' => $failure]);
        }
    }
}
