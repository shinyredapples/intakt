## Tooling

| Routing `AttributeClassLoader` and Config `LoaderResolver` | the `registration` gate of `bin/check` wraps the attribute class loaders of the booted `prod` console's routing resolver, records the routes each attribute load produces, and refuses a config route that replaces one under the same name | done | #4572, `config/gates/src/RegistrationGate.php` |
