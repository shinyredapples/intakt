## Tooling

| Routing `RouteCollection::addAlias()` and `addNamePrefix()` | the `registration` gate of `bin/check` adds one marked alias per attribute route to each load, which every `name_prefix` renames with its collection, so a config route is judged a replacement on the name the attribute route ends with in the final collection, also after config displaced it inside a prefixed import; it reads the routes in a plain load and in one whose `Route` copies follow clones, and refuses routes that differ between the two | done | #5082, `config/gates/src/RegistrationGate.php` |
