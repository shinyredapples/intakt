## Tooling

| Yaml component (`Yaml::PARSE_CONSTANT`, `Yaml::PARSE_CUSTOM_TAGS`) | the `registration` gate of `bin/check` reads the YAML files under `config/` with the flags Symfony's own loaders use and refuses a route or `console.command` tag of an `Intakt\` class registered there | in progress | #2508, `config/gates/src/AttributeRegistrationGate.php` |
| EventDispatcher `#[AsEventListener]` as the only way to listen | the `architecture` gate refuses a class in `src/` that implements `EventSubscriberInterface`; the strict verdict listener declares its `ResultEvent` listener at priority 10 with the attribute | in progress | #2508, `config/gates/src/Architecture/Rules/ListenersUseAttributes.php`, `src/Core/Review/Infrastructure/StrictVerdictSubscriber.php` |
