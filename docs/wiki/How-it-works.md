What happens between a build request and a published site, and the rules publish and publish-worker
share.

## Overview

```mermaid
flowchart LR
    nextcloud[Nextcloud] -- "POST /static-sites" --> proxy[host proxy]
    visitors[visitors] -- "GET /sites/" --> proxy
    proxy -- "/" --> gateway["nginx-fpm-gateway (nginx)"]
    gateway --> publish["publish (PHP-FPM)"]
    publish -- "sites, builds" --> postgres[(Postgres)]
    postgres -- builds --> worker["publish-worker × n"]
    worker -- status --> postgres
    worker -- "content download, status callback" --> nextcloud
    worker -- writes --> sites[("sites/")]
    proxy -- "/sites/" --> sites
```

| Component | Runs as | Does |
| --- | --- | --- |
| host proxy | nginx or any proxy on the host | Terminates TLS. Forwards `/` to `nginx-fpm-gateway`, serves the published sites at `/sites/` |
| `nginx-fpm-gateway` | nginx container | Passes every request to PHP-FPM in `publish` over FastCGI |
| `publish` | PHP-FPM container | Checks the bearer token and the request, stores the site and queues a `BuildJob`, answers `202` |
| `postgres` | `postgres:18-alpine` container | Holds the sites, the collectives and the build queue |
| `publish-worker` | PHP CLI containers, `PUBLISH_WORKER_REPLICAS` of them, default 2 | Takes one job at a time: downloads, renders, swaps the site into `sites/`, calls back |

## Authentication

`POST /static-sites` requires `Authorization: Bearer <PUBLISH_API_TOKEN>`. The scheme is case-sensitive,
and the token may contain `A-Z a-z 0-9 - _ + ~ / .` with optional trailing `=`; hex, base64 and
base64url all qualify.

- A firewall in `config/packages/security.yaml` checks the token. Its one `access_control` rule
  requires `ROLE_API` for every path, so a new endpoint is protected unless that file says
  otherwise.
- The check runs on `kernel.request`, before the controller: a malformed body without a token is a
  `401`. Routing runs earlier, so an unknown path is a `404`.
- `/health` has `security: false`, so a probe with a stale `Authorization` header still gets `200`.
- `/auth-verification` answers `200` only with a valid token, so Collectives can test its URL and
  token before sending builds. A missing or wrong token is a `401`.
- A blank `PUBLISH_API_TOKEN` answers every request with `401`. An unset one cannot be resolved,
  so a request with a token gets a `500`. Either way nothing is enqueued.

## Validation

publish checks every field of a build request; the
[API reference](https://nextcloud-publish.github.io/publish/) lists the rules. publish-worker does not
check them again and uses `static_site_id`, `slug` and `build_id` as directory names, so publish
is the only check.

`ALLOWED_NEXTCLOUD_ORIGINS` lists the origins of the Nextclouds that send builds: scheme, host and
optional port, no path, comma-separated, e.g. `http://192.168.0.123:8080,https://cloud1.com`.
`content_download_url` and `callback_status_url` must have the scheme, host and port of one of
them, case-insensitive, where no port is 80 or 443, and without subdomains; otherwise a create,
update or delete answers `400 <field> origin not allowed`. A leaked API token alone thus cannot
make publish-worker download from or call back to elsewhere. `ALL` allows any `http` or `https`
URL. Unset, empty or with an entry that is not an origin, every `/static-sites` request with a
valid token gets a `500` that names the cause, so a misconfigured deployment is closed and loud.

publish-worker does not check the URLs again. It follows no redirects, neither of the download nor
of the callback, so an open redirect on an allowed origin leads nowhere. Private addresses are
allowed, so a Nextcloud on the local network works.

## Slug check

`POST /static-sites/slug-available` with `{"data": {"slug": "..."}}` answers
`{"data": {"available": true}}` when no stored site holds the slug, whatever that site's status, and
`false` otherwise. It stores and queues nothing, so a create can still answer `409` when another
site took the slug in between.

## The build message

| Request | Operation | Fields under `data` |
| --- | --- | --- |
| `POST /static-sites` | `create` | `static_site_id`, `build_id`, `slug`, `nextcloud_instance_id`, `collective_id`, `title`, `content_download_url`, `callback_status_url`, `render_options` |
| `PATCH /static-sites/{id}` | `update` | `build_id`, `nextcloud_instance_id`, `collective_id`, `title`, `content_download_url`, `callback_status_url`, optional `render_options` |
| `DELETE /static-sites/{id}` | `delete` | `nextcloud_instance_id`, `collective_id`, `callback_status_url` |

Collectives generates both ids, `static_site_id` and the `build_id` of every create and update, as UUIDv7.
`StaticSiteController` stores the site in `static_site` as `pending` with the request's
`build_id` and queues the build in the same transaction. If either fails, neither is stored: a
create leaves no entry, an update or delete leaves the entry as it was.

Every site belongs to one collective. `collective_id` is only unique within one Nextcloud
instance, so `nextcloud_instance_id` and `collective_id` together identify it, as the primary key
of the `collective` table. A create links the site to that collective, storing the collective
with its first site. `collective_id` is an integer, sent as a JSON number and stored as its decimal
string. publish does not remove a collective, also not with its last site.

A create answers `409` when the `static_site_id` is already stored or another site holds the
`slug`. An update or delete answers `404` for an unknown id, `409` when its
`nextcloud_instance_id` and `collective_id` are not the site's, and `409` while the site's last
operation is pending, unless it has been pending for longer than `PENDING_TIMEOUT_SECONDS`
(default 600). A site never moves to another collective, and only its own collective removes it.
An update also answers `409` when its `build_id` does not sort after the stored one, so a
repeated or stale request changes nothing. An update keeps the site's `slug`.

A `202` has no body. Every `400`, `404`, `409` and `503` from these endpoints has the body
`{"data": {"error_message": "..."}}`.

`StaticSiteController` dispatches an `App\Message\BuildJob` through
[Symfony Messenger](https://symfony.com/doc/current/messenger.html).
`config/packages/messenger.yaml` routes it to the `builds` transport, which inserts it into the
table `messenger_messages`. publish has no handler for it.

The body is JSON from Messenger's `symfony_serializer`; the class's property names are the keys:

```json
{ "build_id": "...", "static_site_id": "...", "operation": "create", "slug": "...",
  "callback_status_url": "...", "created_at": "...", "title": "...",
  "content_download_url": "...", "render_options": null }
```

A delete has `build_id`, `title` and `content_download_url` `null`, and keeps the site's stored `build_id`. Messenger adds a `type` header with the
class name and `X-Message-Stamp-*` headers.

`render_options` is any JSON value from the request, `null` when it is absent. publish and
publish-worker pass it on unchecked; ssg-library validates it and lists the
[options](https://github.com/nextcloud-publish/ssg-library#render-options).

publish-worker decodes the body into its own `App\Message\BuildJob`, found by the `type` header. Both
classes have the same namespace, name and properties, and `operation` is required, so they change
together; a message that does not decode is dropped without a callback.

## The queue

The queue is the table `messenger_messages` in publish's database, used through Messenger's
[Doctrine transport](https://symfony.com/doc/current/messenger.html#doctrine-transport). A
migration in publish creates it; neither service creates it at runtime (`auto_setup: false`).

- A worker takes the oldest due message with `FOR UPDATE SKIP LOCKED` and sets its `delivered_at`,
  so no two workers take the same one. It deletes the message when the build is done.
- While it builds, the worker renews `delivered_at` (`--keepalive`). A message whose `delivered_at`
  is older than 120s (`redeliver_timeout`) belongs to a worker that died, and the next worker takes
  it. The lost build counts as an attempt.
- A retry is a new message with a later `available_at`.

## The build

publish-worker takes one message at a time: it downloads the archive, extracts it, renders the pages
with [ssg-library](https://github.com/nextcloud-publish/ssg-library), and swaps the site into
`sites/<slug>/`. Then it PATCHes the outcome to `callback_status_url`.

A delete builds nothing: publish-worker removes `sites/<slug>/`, then the entry, then reports
`deleted`.

| Outcome | What happens |
| --- | --- |
| Success | create and update: the site goes live, `static_site.status` becomes `published`, and `published` with the `publish_url` is reported. Delete: the site and its entry are gone, and `deleted` is reported |
| Transient failure | retried once after 15s, then handled as a permanent failure |
| Permanent failure | `failed` is reported. A create first removes its site and its entry; an update or delete keeps what is published and marks the entry `failed` |

The callback body is `{"status": "published", "data": {"publish_url": ...}}`,
`{"status": "deleted", "data": {}}` or `{"status": "failed", "data": {"error_message": ...}}`.
Nextcloud has to accept all three. Delivery is at-least-once, so Nextcloud must treat a repeated
status as one.

A failed create leaves nothing behind, so Collectives can POST the site again with a new
`build_id`. Only when publish-worker cannot reach the database does the entry stay; the next POST
then gets a `409` until an operator removes it.

[build-pipeline.md](https://github.com/nextcloud-publish/publish-worker/blob/main/docs/build-pipeline.md)
in publish-worker describes the directories, the swap and the retries in detail.
