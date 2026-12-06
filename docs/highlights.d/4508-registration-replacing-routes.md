## Tooling

| Routing `AttributeClassLoader` behind Config's `LoaderResolver` | the `registration` gate of `bin/check` wraps every attribute class loader the booted router reaches, records the routes each attribute load gives, and refuses a config route that replaces one of them under its name | done | #4508, `config/gates/src/RegistrationGate.php` |
