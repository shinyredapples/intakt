# The boot image a project without a review job image boots its heads in (src/Plugin/LocalGitForge/UseCase/BootHead/InstanceBoot.php); built on the engine's host as intakt-boot.
# Tags only, like docker/egress-proxy, because the build sandbox has no registry access: whoever has it appends @sha256:<index digest>. PHP 8.5.12 is the patch job images pin.
FROM php:8.5.12-cli

COPY --from=composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0 /usr/bin/composer /usr/local/bin/composer
COPY --from=mlocati/php-extension-installer:2.13.2 /usr/bin/install-php-extensions /usr/local/bin/install-php-extensions

# curl because the job's start check tries each allowlisted host with it; git and unzip because Composer fetches packages with them.
RUN apt-get update \
    && apt-get install -y --no-install-recommends ca-certificates curl git unzip \
    && rm -rf /var/lib/apt/lists/*

# Extensions many PHP projects require beyond the base image's. A project that needs another fails its install on main as on its heads, so its gate stays off instead of sending a head back; such a project names a review job image built for it.
RUN install-php-extensions intl zip bcmath pcntl
