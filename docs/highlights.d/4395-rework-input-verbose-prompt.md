## Symfony components

| Console verbosity shows the rework prompt | `intakt:build:rework` prints only the counts of the assembled builder input; with `-v` (`SymfonyStyle::isVerbose()`) it also prints the prompt the builder would receive as raw output (`OutputInterface::OUTPUT_RAW`, control bytes escaped), every outside text in its fence | in progress | #4395 (part 2 of #1817), `src/Core/Build/UseCase/ReworkPullRequest/ReworkPullRequestCommand.php` |
