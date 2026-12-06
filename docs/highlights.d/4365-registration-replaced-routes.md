## Tooling

| Routing `AttributeClassLoader`, Config `LoaderResolver` and FrameworkBundle `JsonDescriptor` | the `registration` gate of `bin/check` wraps the attribute class loaders of the booted `prod` console's routing loaders to record the routes they make, refuses a config route that replaces one, and describes the routes it loaded as `debug:router` does to refuse a collection that changes between loads | done | #4365, `config/gates/src/Registration/ReloadedRoutes.php` |
