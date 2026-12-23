<?php

declare(strict_types=1);

namespace Intakt\Core\Maintainer\Domain;

use Intakt\Plugin\Forge\Contract\AdvisoryBlocker;

// Written from the recorded finding by plain code, because no model and no CI log may word an issue that asks for a dependency update.
final readonly class AdvisoryBlockerText
{
    // Both limits keep the text below what a forge stores (256 characters of a title and 65536 of a body on GitHub), because a refused create would leave the finding without an issue.
    private const int TITLE_NAMES = 200;
    private const int LISTED = 100;

    public static function of(AdvisoryFinding $finding): AdvisoryBlocker
    {
        return new AdvisoryBlocker($finding->fingerprint(), self::title($finding->packages()), self::body($finding));
    }

    /**
     * @param list<string> $packages
     */
    private static function title(array $packages): string
    {
        $named = [];

        foreach ($packages as $package) {
            if ([] !== $named && strlen(implode(', ', [...$named, $package])) > self::TITLE_NAMES) {
                break;
            }

            $named[] = $package;
        }

        return sprintf('Update %s%s: security advisories on main', implode(', ', $named), self::rest(count($packages) - count($named)));
    }

    private static function rest(int $more): string
    {
        return $more > 0 ? sprintf(' and %d more', $more) : '';
    }

    private static function body(AdvisoryFinding $finding): string
    {
        $listed = array_map(self::line(...), array_slice($finding->advisories, 0, self::LISTED));
        $more = count($finding->advisories) - count($listed);

        return implode("\n\n", [
            sprintf('CI fails the dependency audit on the packages main locks. Intakt audited the `composer.lock` of main at %s itself and found these security advisories:', $finding->main->hash),
            implode("\n", $more > 0 ? [...$listed, sprintf('- and %d more', $more)] : $listed),
            'The list also holds advisories that main\'s `composer.json` ignores.',
            'Update these packages in `composer.lock`. This is done when `composer audit --locked` reports none of these advisories on main.',
            'Other open pull requests fail the same audit until the fix is merged and main is merged into them. A rerun of an old head keeps its old lock file.',
        ]);
    }

    // In code spans with their backticks replaced, because the package repository a project names chooses these texts and they must neither end the span nor mention or link anything.
    private static function line(Advisory $advisory): string
    {
        return sprintf('- `%s`: `%s`', str_replace('`', '\'', $advisory->package), str_replace('`', '\'', $advisory->id));
    }
}
