# syntax=docker/dockerfile:1

# Base images pinned by digest (tag resolved 2026-11-21 from Docker Hub):
# php:8.6-cli    -> sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50
# composer:2     -> sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e
# Refresh both together with `docker buildx imagetools inspect <image>:<tag>`.

# Build stage: compilers, git/unzip and composer live here only.
FROM php:8.6-cli@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50 AS build

WORKDIR /app

# pcntl lets the polling example stop cleanly on SIGTERM
# hadolint ignore=DL3008
RUN apt-get update \
    && apt-get install -y --no-install-recommends git unzip \
    && docker-php-ext-install pcntl \
    && rm -rf /var/lib/apt/lists/*

COPY --from=composer:2@sha256:e9b7acaf51666397cca0df2e570b7e1bf01a3bb8154737244025b6e215baaa0e /usr/bin/composer /usr/local/bin/composer

COPY composer.json composer.lock ./
RUN --mount=type=cache,target=/root/.cache/composer \
    composer install --no-dev --no-interaction --no-progress --no-autoloader --prefer-dist

# Only what the bot needs at runtime: no tests, docs, .env or VCS files
COPY bin/ bin/
COPY src/ src/
COPY examples/ examples/
RUN composer dump-autoload --no-dev --optimize

# Runtime stage: same pinned PHP base, but without git, unzip or composer.
FROM php:8.6-cli@sha256:a0db6ef9e38b73a8f87ea30c1797bbb7425f4213488c98d43a25d989916b0a50

WORKDIR /app

COPY --from=build /usr/local/lib/php/extensions/ /usr/local/lib/php/extensions/
COPY --from=build /usr/local/etc/php/conf.d/ /usr/local/etc/php/conf.d/
RUN groupadd --gid 10001 bot \
    && useradd --system --uid 10001 --gid 10001 --no-create-home --shell /usr/sbin/nologin bot

COPY --from=build --chown=10001:10001 /app /app

USER 10001:10001

# Long polling by default; override the command to run your own bot
CMD ["php", "examples/polling.php"]
