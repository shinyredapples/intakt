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
    // Last, because a job drops every capability under no-new-privileges, so the kernel refuses to exec a file with file capabilities (#4714).
    public static function withoutFileCapabilities(): array
    {
        return [
            // The step is written for /bin/sh; a review image would otherwise run it under the project's own SHELL (Bash with failglob aborts on an unmatched glob).
            'SHELL ["/bin/sh", "-c"]',
            'RUN set -eu; left=""; \\',
            // getcap's status and output are both checked, because a failed read prints nothing.
            '    has_caps() { out="$(getcap "$1" 2>&1)" || { echo "getcap failed on $2${out:+: $out}" >&2; exit 1; }; \\',
            '        case "$out" in "") return 1 ;; "$1 "*) return 0 ;; *) echo "getcap failed on $2: $out" >&2; exit 1 ;; esac; }; \\',
            '    IFS=:; set -f; \\',
            '    for dir in $PATH; do set +f; \\',
            // A relative or empty entry is skipped, because at run time it resolves against the mounted checkout, not a folder of the image.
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
