## Tooling

| Routing `AttributeClassLoader` and Config `LoaderResolver` | the `registration` gate of `bin/check` wraps the attribute class loaders of the booted `prod` console's route loader, so it refuses a config route that replaces an imported attribute route under its name | done | #4430, `config/gates/src/RegistrationGate.php` |
