<?php

declare(strict_types=1);

namespace Intakt\Tests\Support;

use RuntimeException;
use Symfony\Component\Process\Process;

final class ProjectCopy
{
    // Meant to run once per test class, because no test writes to vendor.
    private const string SCRIPT = <<<'SH'
        set -e
        root=$(cd "$0" && pwd -P)
        project=$1
        shift
        cd "$project"
        find . -mindepth 1 -maxdepth 1 ! -name vendor -exec rm -rf {} +
        # Kept only while its installed packages are the checkout's (the same installed.json content), because a folder left by a killed run with the same process id may hold the vendor of an older checkout.
        # The content, not the inode, because the copy has inodes of its own.
        # And only for the same checkout, because the package links point into the checkout that made them, so another checkout with the same packages would load the first one's code.
        if ! cmp -s vendor/composer/installed.json "$root"/vendor/composer/installed.json 2>/dev/null || [ "$(cat vendor/.copied-from 2>/dev/null)" != "$root" ]; then
            rm -rf vendor vendor.partial
            mkdir vendor.partial
            # The autoload files and vendor/bin are copied, because they find the project from their own folder, so a link would resolve the project to the checkout.
            # Each package folder is a link, because a full copy (about 190 MB) per test process filled the CI's 1 GB temporary directory when four ran side by side.
            # Not hard links, because each link changes the change time of the checkout file's inode, which bin/check --reuse counts.
            for entry in "$root"/vendor/* "$root"/vendor/.[!.]*; do
                [ -e "$entry" ] || [ -L "$entry" ] || continue
                name=${entry##*/}
                case $name in
                    # Never linked, because printf below would write through the link into the marker of the copy refreshed from.
                    .copied-from) ;;
                    composer|bin|autoload.php|autoload_runtime.php) cp -a "$entry" vendor.partial/ ;;
                    *) ln -s "$entry" vendor.partial/"$name" ;;
                esac
            done
            printf '%s\n' "$root" > vendor.partial/.copied-from
            # Built under another name, because a copy that stops partway must never count as vendor.
            mv vendor.partial vendor
        fi
        cd "$root"
        cp -a "$@" "$project"/
        SH;

    public static function refresh(string $root, string $project, string ...$paths): void
    {
        $process = new Process(['sh', '-c', self::SCRIPT, $root, $project, ...$paths]);
        $process->run();

        // The error output first and the script left out, because a report cuts a long message and the script alone filled it.
        if (!$process->isSuccessful()) {
            throw new RuntimeException(sprintf('copying the project to %s failed with exit code %s: %s', $project, $process->getExitCode() ?? 'none', trim($process->getErrorOutput())));
        }
    }
}
