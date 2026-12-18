A STRIDE threat model of publish with external building. Every element of the data flow diagram is checked for the threat types that apply to it.

| | Threat | Property it breaks |
| --- | --- | --- |
| S | Spoofing: pretending to be someone or something else | authentication |
| T | Tampering: changing data or code | integrity |
| R | Repudiation: denying an action, with no record to prove it | traceability |
| I | Information disclosure | confidentiality |
| D | Denial of service | availability |
| E | Elevation of privilege | authorisation |

External entities are checked for S and R, processes for all six, data stores for T, I and D (logs also for R), data flows for T, I and D. Each row names the threat, the measure in place, the risk that remains, and a rating of likelihood × impact.
Remaining risks that need work are listed in [Threats and measures](../least-authority/threats-and-measures.md).

## Scope

Publish with external building, one or more Nextcloud servers with Collectives, the job queue in Postgres.
The sites are served by the same host proxy as the API.

Assumptions:
- Nextcloud and its admins are trusted.
- A collective member can be malicious: their content crosses TB4.

## Data flow diagram

```mermaid
flowchart LR
    user(["Collectives user"])
    visitor(["Site visitor"])
    admin(["Admin"])

    subgraph nc ["Nextcloud server (per Nextcloud)"]
        collectives["Collectives"]
    end

    subgraph host ["Publish host"]
        proxy["Host proxy (nginx)"]
        api["publish API"]
        worker["publish-worker"]
        db[("Postgres: static_site, job queue")]
        builds[("builds/")]
        sites[("sites/")]
        logs[("Logs")]
    end

    user -- "1. edit pages, publish" --> collectives
    collectives -- "2. POST/PATCH/DELETE /static-sites, bearer token" --> proxy
    proxy -- "3. request" --> api
    api -- "4. static_site row, job" --> db
    db -- "5. job" --> worker
    worker -- "6. GET content_download_url" --> collectives
    worker -- "7. extract archive, render" --> builds
    worker -- "8. publish site" --> sites
    worker -- "9. PATCH callback_status_url" --> collectives
    worker -- "10. status" --> db
    api -- "log lines" --> logs
    worker -- "log lines" --> logs
    visitor -- "11. GET /sites/slug/" --> proxy
    proxy -- "12. read files" --> sites
    admin -- "configure .env, proxy, compose" --> host
```

## Trust boundaries

| # | Boundary | What crosses it |
| --- | --- | --- |
| TB1 | Internet / publish host | build requests from Nextcloud (2), site requests from visitors (11) |
| TB2 | Nextcloud server / publish host | build requests (2), content download (6), status callback (9) |
| TB3 | publish API / publish-worker | the job in Postgres (4, 5): the API checks the request, the worker trusts the job |
| TB4 | publish-worker / user content | the archive (6, 7): Markdown and attachments written by collective members |
| TB5 | publish host / visitor's browser | the published pages (11, 12), which run in the browser on the sites' origin |

## Threats per element

Ratings are high, medium or low.

### External entities (S, R)

| Element | | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- | --- |
| Collectives user | S | Someone acts as a member with a stolen Nextcloud session | Nextcloud's authentication | – (Nextcloud) | – |
| Collectives user | R | A member denies having published harmful content | Collectives stores who created the site; Nextcloud keeps page versions | publish does not know the user, only the Nextcloud | low |
| Nextcloud server, as client of publish | S | Anyone with `PUBLISH_API_TOKEN` acts as a Nextcloud | bearer token; `ALLOWED_NEXTCLOUD_ORIGINS` limits where download and callback URLs point | one token for all Nextcloud servers: [API key per Nextcloud](../least-authority/threats-and-measures.md#auth) | medium |
| Nextcloud server, as client of publish | R | publish cannot tell which Nextcloud sent a request | logs carry the client address | the shared token does not identify the server: [API key per Nextcloud](../least-authority/threats-and-measures.md#auth) | low |
| Site visitor | S, R | – | sites are public and visitors anonymous by design | – | – |
| Admin | S | Someone with access to the host acts as admin | host access (SSH) | – (host) | – |
| Admin | R | A change to `.env`, the proxy or the compose file leaves no record | – | no audit trail for configuration changes | low |

### Process: publish API

| | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- |
| S | A client without the token calls the API | bearer token on every route except `/health`, compared with `hash_equals()`; an empty configured token rejects everything; a wrong token is logged with the client address | – | low |
| T | A request is changed in transit | TLS at the host proxy | – | low |
| T | Crafted fields reach the worker or the file system | `static_site_id` and `build_id` must be UUIDv7, `slug` matches `[A-Za-z0-9_-]{1,128}`, `title` 1–200 characters, both URLs `http`/`https` on an origin in `ALLOWED_NEXTCLOUD_ORIGINS` | `render_options` passes unchecked to ssg-library, which validates it | low |
| R | Nobody can tell who created, changed or deleted a site | logs `Build enqueued` with the `build_id`, `Build request rejected` with the reason | the shared token does not say which Nextcloud sent the request | low |
| I | Responses reveal internals | no `X-Powered-By`; `server_tokens off` in the sample proxy; error answers carry only a message | a misconfigured `ALLOWED_NEXTCLOUD_ORIGINS` answers a `500` that names the cause | low |
| I | A client learns about other Nextclouds' sites | – | any token holder can check any slug (`slug-available`) and act on any `static_site_id` | medium |
| D | Many requests fill the queue or the database | the proxy lets through only the API's paths, request bodies up to 64 KiB; one pending operation per site, `409` otherwise | no rate limit: [build rate limiting](../least-authority/threats-and-measures.md#resource-exhaustion) | medium |
| E | A token holder acts on sites of another Nextcloud | – | one token for all servers: [API key per Nextcloud](../least-authority/threats-and-measures.md#auth) | medium |
| E | Injection into SQL or paths | Doctrine with bound parameters; ids and slug restricted to safe characters | – | low |

### Process: publish-worker

| | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- |
| S | Someone answers the download or the callback in place of Nextcloud | both URLs must be on an origin in `ALLOWED_NEXTCLOUD_ORIGINS`; no redirects | an `http` origin can be answered by anyone on the network path | low |
| S | Someone puts a job into the queue directly | the queue is in Postgres, reachable only on the compose network with the database password | – | low |
| T | The archive is changed in transit | TLS when the Nextcloud origin is `https` | none for an `http` origin | low |
| T | A crafted archive writes outside `builds/<build_id>/` | GNU tar's defaults strip a leading `/` and skip members containing `..`; ssg-library skips symlinks and dotfiles and copies only allow-listed attachment types | `ArchiveExtractor` adds no checks of its own | medium |
| T | A job writes outside `sites/<slug>/` | `slug` and ids are checked in publish | the worker trusts the queue and does not check again (decided) | low |
| R | A build cannot be traced | every log line of a build carries its `build_id` | – | low |
| I | SSRF: the worker fetches internal services | the origin allow-list in publish; no redirects | `ALLOWED_NEXTCLOUD_ORIGINS=ALL` lifts it; the worker reaches Postgres and every host on its network | medium |
| I | A failure callback reveals internals | the error message is flattened, its known paths named, and cut at 500 characters | goes only to Nextcloud | low |
| D | A large archive, many files or a decompression bomb fill the disk or memory | `max_duration` on the download; the build directory is removed after the build | no limit on download size, extracted size or file count; no memory or CPU limits on the containers: [resource exhaustion](../least-authority/threats-and-measures.md#resource-exhaustion) | high |
| D | Markdown that is expensive to parse blocks a worker | – | no time limit on rendering, no nesting or size limits: [resource exhaustion](../least-authority/threats-and-measures.md#resource-exhaustion) | medium |
| E | A bug in tar, league/commonmark or HTMLPurifier runs code in the worker | non-root user in its own container | that code can write every site in `sites/`, and read and change every `static_site` row with the database password | medium |

### Process: host proxy

Measures as in the sample nginx config in Deploy publish.

| | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- |
| S | Someone poses as the publish host to Nextcloud or to visitors | TLS certificate for the publish domain | – | low |
| T | A request or response is changed in transit | TLS; HSTS | – | low |
| R | Requests cannot be traced | nginx access log | – | low |
| I | The proxy reveals files or versions | serves only `sites/` and the API's paths, everything else `404`; no directory listing; `server_tokens off`; no symlinks followed in `sites/` | – | low |
| D | Many requests to the sites or the API | request bodies up to 64 KiB; `keepalive_timeout 10` | no rate limit (`limit_req` was left out of the sample) | medium |
| E | A request reaches something other than the API's endpoints | only the API's paths go to `127.0.0.1:8080`; `sites/` only to `GET` and `HEAD` | – | low |
| E | A script in a published page uses the API, which has the same origin | the API needs a bearer token, which the browser never sends on its own | – | low |

### Data stores (T, I, D; R for logs)

| Store | | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- | --- |
| Postgres | T | Someone changes `static_site` rows or jobs | no published port, reachable only on the compose network with the database password | publish and publish-worker use the same database user with full rights | medium |
| Postgres | I | Someone reads the ids and URLs of every site | as above | a compromised publish or worker reads every `static_site_id` and `build_id` | medium |
| Postgres | D | Many sites or jobs fill the database | one pending operation per site | no quota, no rate limit: [quota](../least-authority/threats-and-measures.md#resource-exhaustion) | medium |
| `builds/` | T | One build changes another build's files | a directory per `build_id` | all workers run as the same user | low |
| `builds/` | I | Content stays on disk after a build | the build directory is removed after the build | – | low |
| `builds/` | D | Extracted archives fill the disk | as for publish-worker | no limit on extracted size or file count | high |
| `sites/` | T | A published site is changed | only publish-worker writes it; the proxy only reads | a compromised worker can change every site | medium |
| `sites/` | I | A site is visible before it goes live | it is rendered into `sites/.staging/<build_id>/` and then moved into place | the sample nginx config does not refuse dot directories, so `/sites/.staging/<build_id>/` is served while a build is being published | low |
| `sites/` | D | Published sites fill the disk | – | no quota on number or size of sites: [quota](../least-authority/threats-and-measures.md#resource-exhaustion) | medium |
| Logs | T, R | Log lines are changed or removed | files on the host, rotated by logrotate | not append-only, no copy off the host | low |
| Logs | I | Logs reveal secrets or personal data | the API token is not logged | every line carries `static_site_id` and `build_id`, which work as a secret ([Auth](../least-authority/threats-and-measures.md#auth)); client addresses are personal data | medium |
| Logs | D | Log lines fill the disk | logrotate | – | low |

### Data flows (T, I, D)

Flows inside the publish host (7, 8, 10, 12) are covered by the data stores above.

| Flow | Boundary | | Threat | Measure | Remaining risk | Rating |
| --- | --- | --- | --- | --- | --- | --- |
| 2, 3 build request | TB1, TB2 | T, I | The request, with the API token and both URLs, is read or changed on the way | TLS to the publish domain | – | low |
| 2, 3 build request | TB1, TB2 | D | Requests flood the API | see host proxy and publish API | no rate limit | medium |
| 4, 5 job | TB3 | T | A job is changed between API and worker | only publish and publish-worker reach Postgres | the worker does not check the job again (decided) | low |
| 4, 5 job | TB3 | I | The job reveals the URLs and ids | as above | see Postgres | medium |
| 4, 5 job | TB3 | D | Jobs pile up in the queue | one pending operation per site | no rate limit, no quota | medium |
| 6 download | TB2, TB4 | T | The archive is changed on the way | TLS for an `https` origin | none for an `http` origin | low |
| 6 download | TB2, TB4 | I | The archive is read on the way | as above | the content is about to be published anyway | low |
| 6 download | TB2, TB4 | D | A slow or huge download holds a worker or fills the disk | `max_duration` on the whole transfer, `timeout` between chunks | no size limit | high |
| 9 callback | TB2 | T | Someone changes the status on the way | TLS for an `https` origin | none for an `http` origin | low |
| 9 callback | TB2 | I | The callback reveals the ids or internals | the ids are already in the URL Nextcloud issued; the error message is shortened | – | low |
| 9 callback | TB2 | D | A slow Nextcloud holds a worker | `timeout` and `max_duration` on the request | – | low |
| 11 site request | TB1, TB5 | T | The page is changed on the way | TLS; HSTS | – | low |
| 11 site request | TB1, TB5 | I | A script in a page reads data from the visitor's Nextcloud | HTMLPurifier in the build; CSP and `nosniff` in the sample nginx config; Nextcloud's cookies are scoped to its own host | on the same site as Nextcloud a script can still set cookies for it (cookie tossing): another domain is recommended in Deploy publish | medium |
| 11 site request | TB1, TB5 | D | Many visitors or a crawler overload the host | `GET` and `HEAD` only | no rate limit | low |
