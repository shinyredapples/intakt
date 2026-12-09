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
    // Last, because a job container drops every capability under no-new-privileges, where the kernel refuses to exec a file with file capabilities (FrankenPHP's cap_net_bind_service, #4714); job servers listen on unprivileged ports, so none needs one.
    public static function withoutFileCapabilities(): array
    {
        return [
            'RUN set -eu; IFS=:; left=""; \\',
            '    for dir in $PATH; do for file in "$dir"/*; do \\',
            '        [ -f "$file" ] || continue; \\',
            '        target="$(readlink -f "$file")"; \\',
            '        [ -z "$(getcap "$target")" ] || setcap -r "$target"; \\',
            '        [ -z "$(getcap "$target")" ] || left="$left $file"; \\',
            '    done; done; \\',
            '    [ -z "$left" ] || { echo "file capabilities left on:$left" >&2; exit 1; }',
        ];
    }
}
