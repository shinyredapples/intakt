## Symfony components

| Console signal handling and Process for a drained deploy | `intakt:drain --wait -- <command>`: `#[MapInput]` maps `--wait` and the command's words; `SignalableCommandInterface` turns SIGINT, SIGTERM and SIGHUP into a stop that ends the command's processes and lifts the drain instead of exiting; `Process` starts the command under `setsid` with an argument list and passes its output through | in progress | T69 (#4717), `src/Core/Budget/UseCase/Drain/DrainCommand.php`, `src/Core/Budget/UseCase/Drain/DeployProcesses.php` |
