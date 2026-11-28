## Tooling

| Routing `#[Route]` and Console `#[AsCommand]` as the only way to register | the `registration` gate of `bin/check` boots the `prod` console, reads `debug:router` and `debug:container --tag=console.command`, and refuses a route or command of an `Intakt\` class that its attributes (read with Routing's `AttributeRouteControllerLoader`) do not declare | done | #4160, `config/gates/src/RegistrationGate.php`, `config/gates/src/BootedConsole.php` |
