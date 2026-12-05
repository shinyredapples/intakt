## Symfony components

| Messenger 8 transport serializer and HttpClient 8 `stream()` for the concurrent consumer journey | the journey support reads the Doctrine transport's queue rows with the transport serializer and streams scripted and real responses together; `amphp/parallel` is a dev dependency, so journeys have it while the image (installed with `--no-dev`) does not; details in `docs/architecture/journeys.md` | in progress | #4289 (part of #4236), `tests/Journeys/Support/InstanceDatabase.php`, `tests/Journeys/Support/ScriptedHttpClient.php` |
