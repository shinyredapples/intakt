<?php

declare(strict_types=1);

namespace Intakt\Core\Job\UseCase\BuildJobImage;

final readonly class JobTools
{
    /**
     * @return list<string>
     *
     * @throws JobImageNotBuilt
     */
    public static function steps(): array
    {
        return [
            // curl because the job's start check tries each allowlisted host with it, git because builders and reviewers work in a checkout, libcap2-bin for the file capability step.
            'RUN apt-get update \\',
            '    && apt-get install -y --no-install-recommends ca-certificates curl git unzip nodejs npm libcap2-bin \\',
            '    && rm -rf /var/lib/apt/lists/*',
            sprintf('RUN npm install --global %s \\', implode(' ', CliManifest::installArgumentsFrom(CliManifest::PATH))),
            '    && npm cache clean --force',
        ];
    }

    /**
     * @return list<string>
     */
    // Last, because a job container drops every capability under no-new-privileges, where the kernel refuses to exec a file with file capabilities (FrankenPHP's cap_net_bind_service, #4714). Every file in an absolute PATH folder counts, hidden ones too; PATH is split with globbing off, so a folder named "[bin]" is read as itself. An empty or relative entry is skipped: at run time it resolves against the job's working folder, the checkout mounted then, not a folder of the image, so no build step can guard it. getcap's status and its output are both checked: a failed read prints nothing, and a read that prints anything but "<file> <capabilities>" (a diagnostic on a zero exit) fails the build too. readlink's output keeps a trailing newline of the target's name.
    public static function withoutFileCapabilities(): array
    {
        return [
            // The step is written for /bin/sh; a review image would otherwise run it under the project's own SHELL (Bash with failglob aborts on an unmatched glob).
            'SHELL ["/bin/sh", "-c"]',
            'RUN set -eu; left=""; \\',
            '    has_caps() { out="$(getcap "$1" 2>&1)" || { echo "getcap failed on $2${out:+: $out}" >&2; exit 1; }; \\',
            '        case "$out" in "") return 1 ;; "$1 "*) return 0 ;; *) echo "getcap failed on $2: $out" >&2; exit 1 ;; esac; }; \\',
            '    IFS=:; set -f; \\',
            '    for dir in $PATH; do set +f; \\',
            '    case "$dir" in /*) ;; *) continue ;; esac; \\',
            '    for file in "$dir"/* "$dir"/.[!.]* "$dir"/..?*; do \\',
            '        [ -f "$file" ] || continue; \\',
            '        target="$(readlink -f "$file" && echo x)" || { echo "readlink failed on $file" >&2; exit 1; }; \\',
            '        target="${target%?x}"; \\',
            '        if has_caps "$target" "$file"; then setcap -r "$target" || { echo "setcap failed on $file" >&2; exit 1; }; \\',
            '            if has_caps "$target" "$file"; then left="$left $file"; fi; fi; \\',
            '    done; done; \\',
            '    [ -z "$left" ] || { echo "file capabilities left on:$left" >&2; exit 1; }',
        ];
    }
}
