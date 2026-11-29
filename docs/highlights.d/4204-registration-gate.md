## Tooling

| Routing `AttributeRouteControllerLoader` | the `registration` gate of `bin/check` reads each `Intakt\` controller's `#[Route]` attributes in the booted `prod` console and refuses a route registered in config instead | done | #4204, `config/gates/src/RegistrationGate.php` |
