## Tooling

| Console `#[AsCommand]` | the `registration` gate of `bin/check` reads each `Intakt\` command's `#[AsCommand]` in the booted `prod` console and refuses a command tagged `console.command` in config without it, or under a name the attribute does not declare | done | #4205, `config/gates/src/Registration/CommandsUseTheirAttribute.php` |
