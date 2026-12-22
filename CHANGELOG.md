# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.7.0] - 2026-12-18

Before updating, set `ALLOWED_NEXTCLOUD_ORIGINS` in `.env` to the origin of every Nextcloud that
sends builds, as `.env.example` describes. Without it, publish refuses every request.

Before updating, empty `static_site` (`TRUNCATE static_site`) and remove the published sites: the
new migration links every site to a collective, which an existing site does not have, so it fails
on any entry and the `publish` container does not start.

### Added

- **Breaking:** a create, an update and a delete require `nextcloud_instance_id`, the `instanceid` of the
  Nextcloud, and `collective_id`, the collective's integer id there. Together they identify the
  collective a site belongs to, stored in the new `collective` table; `collective_id` is stored as
  its decimal string. A site never moves to another collective, and
  only its own collective removes it: an update or delete with other ids answers
  `409 collective does not match`.

### Security

- **Breaking:** `ALLOWED_NEXTCLOUD_ORIGINS` lists the origins of the Nextclouds that send builds:
  scheme, host and optional port, no path, comma-separated, e.g.
  `http://192.168.0.123:8080,https://cloud1.com,https://cloud2.de:8443`. `content_download_url`
  and `callback_status_url` must have the scheme, host and port of one of them, where no port is 80
  or 443; otherwise a create, update or delete answers `400 content_download_url origin not
  allowed` or `400 callback_status_url origin not allowed`. A leaked API token alone thus no longer
  makes publish-worker download from or call back to anywhere. `ALL` lifts the restriction.
- Unset, empty or with an entry that is not an origin, every `/static-sites` request is a `500`
  that names the cause. `docker/compose.yaml` requires it; the dev stack uses `ALL`.
- Needs publish-worker 0.8.0, which follows no redirects and allows callbacks to private addresses.
- The sample nginx config in `Deploy-publish` sends a `Content-Security-Policy`, a
  `Permissions-Policy`, `Cross-Origin-Opener-Policy` and the security headers with the published
  sites, and recommends serving them on a domain that is not the same site as Nextcloud (another
  registrable domain, e.g. `publish.example.org` for `cloud.example.com`). The CSP allows no
  frames and no workers, and `X-Frame-Options` is `DENY`: all sites share one origin, so `'self'`
  would let one collective frame another. It serves the sites only to `GET` and `HEAD`, follows no
  symlinks in `sites/` and hides the nginx version.
- The sample nginx config limits the API to 2 requests per second, with bursts of 20, and the sites
  to 50 connections, both per client address. Above a limit it answers `429`.

## [0.6.0] - 2026-11-26

Before updating, copy the new `compose.yaml` and set `POSTGRES_PASSWORD` in `.env`, generated as
`.env.example` describes. Stop the stack, rename `pages/` to `sites/`, and point the host proxy at
it under `/sites/` with `PUBLISH_BASE_URL` to match, as `Deploy-publish` in the wiki shows.

### Added

- A `postgres` service in `docker/compose.yaml`, with the `postgres-data` volume. `POSTGRES_USER`
  and `POSTGRES_VERSION` in `.env` set its user and major version.
- The `publish` container applies pending database migrations when it starts.
- The `static_site` table, created by the first migration: one entry per site with its id, a
  unique slug, a status and the id of its last build.
- `PATCH /static-sites/{id}` rebuilds a site from new content under its `slug`, and
  `DELETE /static-sites/{id}` removes it. An update takes a new `build_id`, a delete only the
  `callback_status_url`. Both answer `404` for an unknown id and `409` while the site's last
  operation is pending; an update also when its `build_id` is not newer than the stored one. Needs
  publish-worker 0.7.0, which handles `operation` and a delete without `build_id`; Nextcloud has
  to accept the new `deleted` callback status.
- `POST /static-sites/slug-available` answers `{"data": {"available": true|false}}`: whether no
  stored site holds the `slug`, so Collectives can check one before a create.
- `PENDING_TIMEOUT_SECONDS` (default `600`): after that long in `pending`, a site takes a new
  update or delete.
- `static_site.updated_at`, the time publish last wrote the entry, added by a migration.
- `publish-worker` gets `DATABASE_URL` in `docker/compose.yaml` and waits for `postgres`: it
  sets `static_site.status` to `published` after a build, or removes the published site and
  deletes the entry when the build fails for good. Needs publish-worker 0.7.0, which reads it.

### Changed

- **Breaking:** `POST /build` becomes `POST /static-sites` and creates the site: it stores a
  `static_site` entry (status `pending`, the id of the queued build) together with enqueueing the
  build, and answers `409` when the `static_site_id` is already stored or another site holds the
  `slug`. A failed enqueue stores nothing. A host nginx that lists the endpoints needs
  `/static-sites` and the paths below it instead of `/build`, as `Deploy-publish` in the wiki shows.
- **Breaking:** the fields of `POST /static-sites` travel under `data`, as `{"data": {...}}`.
- **Breaking:** a `202` has no body, and every `400`, `404`, `409` and `503` of the
  `/static-sites` endpoints answers `{"data": {"error_message": "..."}}` instead of
  `{"status": "...", "error": "..."}`.
- **Breaking:** the client sends `static_site_id` and `build_id`, both UUIDv7, `400` otherwise;
  publish no longer generates the `build_id`. Both are stored and enqueued in lower case.
- **Breaking:** every `BuildJob` carries `operation` (`create`, `update` or `delete`); a delete has
  no `title` and no `content_download_url`. Needs publish-worker 0.7.0, which requires it.
- publish commits the `static_site` entry before it dispatches the build, so publish-worker
  always finds it; a failed dispatch undoes the write and answers `503`.
- **Breaking:** a site's `publish_url` is `<PUBLISH_BASE_URL>/<slug>/`, without the
  `static_site_id`. Needs publish-worker 0.7.0, which publishes sites at `SITES_DIR/<slug>/`.
- **Breaking:** the published sites are in `sites/` instead of `pages/`, mounted at
  `/publish-worker/var/sites`, and the sample serves them at `/sites/`; in the dev stack
  `docker/dev/sites/`. Needs publish-worker 0.7.0, which reads `SITES_DIR`.

### Security

- Symfony 8.1.12, which fixes the advisories composer audit reports for 8.1.11 in the packages
  the API uses.

## [0.5.0] - 2026-11-15

The sample's Compose project is `publish`, its nginx service `nginx-fpm-gateway`, and the worker
`publish-worker`, from the image `ghcr.io/nextcloud-publish/publish-worker`.

Before updating, copy the new `compose.yaml` and stop the old project with
`docker compose -p publish-fpm down`. In `.env`, rename `SSG_WORKER_IMAGE`, `SSG_WORKER_REPLICAS`
and `SSG_WORKER_SENTRY_DSN` to `PUBLISH_WORKER_*`; unset, they fall back to their defaults. Rename
`logs/ssg-worker/` to `logs/publish-worker/`, and point logrotate at `publish-worker.log` in it.
RabbitMQ starts with a new, empty volume, so builds still waiting in `q.builds` are lost. The
compose file needs publish-worker 0.6.0, which reads `BUILDS_DIR` and `PAGES_DIR`.

### Added

- A pushed version tag creates the GitHub release after the image, with the version's CHANGELOG
  section and the `docker pull` command as notes.

### Changed

- `docker/compose.yaml`: the project `publish-fpm` is `publish`, and the service `web` is
  `nginx-fpm-gateway`, in the dev stack too.
- ssg-worker is `publish-worker`: the compose service, the image, the `PUBLISH_WORKER_*` variables,
  the log folder and the mounts under `/publish-worker`. The dev stack builds it from
  `../publish-worker`, and `docker/dev/.env` takes `PUBLISH_WORKER_UID`/`PUBLISH_WORKER_GID`.
- The worker's directories are `var/builds` and `var/pages`, the volume `build-temp` is `builds`; in
  the dev stack `docker/dev/builds/` and `docker/dev/pages/`.

### Fixed

- The dev stack starts from a fresh publish-worker clone: the worker's directories are mounted
  outside its checkout, so Docker no longer creates its `var/` as root.

## [0.4.0] - 2026-11-11

### Added

- `GET /auth-verification` for clients testing their URL and API token: the same `{"status":"ok"}`
  as `/health`, but only with a valid bearer token, `401` otherwise.
- `openapi.yaml` documents `HEAD /health` for uptime monitors, and that `/health` is for
  monitoring and `/auth-verification` for testing the token.
- `render_options` on `POST /build`: any JSON value, passed unchecked to ssg-worker and
  ssg-library, which validates it. An invalid value ends the build with a `failed` callback.

### Changed

- `openapi.yaml` describes the status callback as a `PATCH` with the header `OCS-APIRequest: true`,
  as ssg-worker sends it.
- Code is formatted to PSR-12, and CI and pre-commit check it with PHP-CS-Fixer.

## [0.3.0] - 2026-11-04

### Added

- Logging with Monolog to `var/log/publish.log` and stderr, in line format, from `LOG_LEVEL` up
  (`info`, `debug` in dev). Every line carries the container's `hostname` and a `uid` per request.
  The `request`, `security` and `messenger` channels write from `warning` up in prod.
- `POST /build` logs `Build enqueued` with the `build_id`, `Build request rejected` with the
  reason, and `Could not enqueue build` with the exception behind a `503`. A wrong bearer token
  logs `Rejected API token` with the client address.
- Sentry through Monolog, in prod with `SENTRY_DSN`: `error` lines with an exception and
  uncaught exceptions (500) become events, the request's earlier lines their breadcrumbs. A 4xx is
  not sent.
- `openapi.yaml`, an OpenAPI 3.1 spec of `GET /health`, `POST /build` and the status callback,
  published with Redoc to GitHub Pages from `main`. A test checks the app's answers against it,
  and CI lints it.
- `docker/compose.yaml`, a production sample of nginx, the API, RabbitMQ and ssg-worker. It keeps
  the published sites in `pages/`, the logs in `logs/` and the build scratch in the `build-temp`
  volume, and uses the `:latest` images. RabbitMQ reads its user from
  `docker/rabbitmq/definitions.json`, which the admin creates from `definitions.example.json` with
  a hash of `RABBITMQ_PASSWORD`.
- The wiki page Deploy publish, which sets up the production sample.
- The wiki pages live in `docs/wiki/`; CI pushes them to the GitHub wiki on every push to `main`.

### Changed

- The dev stack serves the API with PHP-FPM behind nginx instead of PHP's built-in server, from
  `docker/dev/Dockerfile`.
- The image in GHCR runs PHP-FPM on port 9000, without dev dependencies, with `APP_ENV=prod` built
  in, the cache warmed and OPcache not checking files for changes.
- Responses carry no `X-Powered-By` header with the PHP version.
- The RabbitMQ user in dev is `publish` instead of `app`, password `secret`. The dev broker config
  is in `docker/dev/rabbitmq/`.
- The development guide and the tests moved from the README to the wiki page Development.
- The README keeps the API link. The layout moved to the wiki page Home, authentication and
  queueing to How it works, the log messages to Troubleshooting, the image tags to Deploy publish
  and the release rule to Development.

### Security

- Symfony 8.1.11, which fixes 15 advisories in the packages the API uses.

## [0.2.0] - 2026-10-30

### Changed

- Images in GHCR are tagged `main` for the newest build of `main`, the branch name for a pull
  request, and `1.2.3`, `1.2`, `1` and `latest` for a release tag `1.2.3` (no `0` during 0.x).
  Every image also gets `sha-<commit>`. CI runs on pushes to `main` and on release tags.

## [0.1.0] - 2026-10-29

### Added

- `POST /build` validates a build request and enqueues it as a `BuildJob` on RabbitMQ for
  `ssg-worker`. It answers `202` once the broker confirms, `400` for an invalid payload and
  `503` when the broker is unreachable.
- `GET /health`.
- Bearer token authentication for `POST /build` with Symfony SecurityBundle, set by
  `PUBLISH_API_TOKEN`.
- `docker/Dockerfile` with the stages `base` (no source) and `release`. PHP reads its time zone
  from `TZ`, default UTC.
- Dev stack in `docker/dev/compose.yaml`: the API, RabbitMQ, two `ssg-worker` instances and a
  Collectives mock.
- CI on pull requests: lint, dependency audit, PHPStan at level 10, tests, and an image pushed to
  GHCR.
- Pre-commit hooks that run the CI lint and test steps.

[Unreleased]: https://github.com/nextcloud-publish/publish/compare/0.7.0...HEAD
[0.7.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.7.0
[0.6.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.6.0
[0.5.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.5.0
[0.4.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.4.0
[0.3.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.3.0
[0.2.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.2.0
[0.1.0]: https://github.com/nextcloud-publish/publish/releases/tag/0.1.0
