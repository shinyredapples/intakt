## Symfony components

| Lock (egress proxy image) | one process builds the release's egress proxy image, whose tag is the digest of its sources; the others try the lock again in pauses and then use that image, because a blocking wait would be broken off by a worker's keepalive signal | in progress | #6052, `src/Core/Job/Infrastructure/EgressProxyImage.php` |
