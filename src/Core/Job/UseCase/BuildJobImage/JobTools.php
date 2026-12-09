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
    // Last, because a job container drops every capability under no-new-privileges, where the kernel refuses to exec a file with file capabilities (FrankenPHP's cap_net_bind_service, #4714); every file a shell can find counts (hidden ones, an empty PATH entry as the working folder), and getcap's status is checked apart from its output, because a failed read prints nothing either.
    public static function withoutFileCapabilities(): array
    {
        return [
            'RUN set -eu; IFS=:; left=""; path="$PATH:"; \\',
            '    for dir in $path; do [ -n "$dir" ] || dir=.; \\',
            '    for file in "$dir"/* "$dir"/.[!.]* "$dir"/..?*; do \\',
            '        [ -f "$file" ] || continue; \\',
            '        target="$(readlink -f "$file")"; \\',
            '        caps="$(getcap "$target")" || { echo "getcap failed on $file" >&2; exit 1; }; \\',
            '        [ -z "$caps" ] || setcap -r "$target"; \\',
            '        caps="$(getcap "$target")" || { echo "getcap failed on $file" >&2; exit 1; }; \\',
            '        [ -z "$caps" ] || left="$left $file"; \\',
            '    done; done; \\',
            '    [ -z "$left" ] || { echo "file capabilities left on:$left" >&2; exit 1; }',
        ];
    }
}
