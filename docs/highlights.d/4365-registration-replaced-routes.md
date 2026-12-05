## Tooling

| Routing `AttributeClassLoader` and Config `LoaderResolver` | the `registration` gate of `bin/check` wraps the attribute class loaders of the booted `prod` console's routing loaders to record the routes they make, and refuses a config route that replaces one | done | #4365, `config/gates/src/RegistrationGate.php` |
