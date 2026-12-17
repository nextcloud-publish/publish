## Main

| Asset | Type | Where it lives | Who holds it | Gives whoever has it |
| --- | --- | --- | --- | --- |
| `PUBLISH_API_TOKEN` | Secret | `.env`, publish's environment, the config of every connected Nextcloud server | publish, every connected Nextcloud server | Create, update and delete any site; make publish-worker download from and PATCH any URL on an origin listed in `ALLOWED_NEXTCLOUD_ORIGINS` |
| `content_download_url` | Secret | the request, the queued `BuildJob`, publish-worker's log (`Build started`) | Nextcloud, publish, publish-worker | Download the collective's pages before they are published |
| `callback_status_url` | Secret | the request, the queued `BuildJob` | Nextcloud, publish, publish-worker | Report any status for the site to Nextcloud |
| Nextcloud session token | Secret | the browser of a Nextcloud user who visits a published site | the visitor's browser | Act as that user in Nextcloud ([deployed pages](threat-model-deployed-pages.md#deliver-content-under-same-subdomain)) |
| Published sites | Data | `sites/<slug>/` | publish-worker writes, the host proxy reads | Write access: change what the collective says under its URL ([deployed pages](threat-model-deployed-pages.md)) |
| Logs | Data | `logs/publish/`, `logs/publish-worker/`, Sentry | publish, publish-worker, Sentry | Read access: ids, slugs, client IPs and `content_download_url` |
| `static_site` table | Data | Postgres | publish, publish-worker | Write access: change which site holds which slug, and the state of its last operation |
| Collective content | Data | in transit from Nextcloud; `builds/<build_id>/` while a build runs, removed after it | Nextcloud, publish-worker | Read access: the collective's pages before they are published |
| The publish host | System | the server that runs the publish stack | the admin of the publish host | Everything on it: `.env`, `sites/`, the logs and every container |
| The domain that serves `/sites/` | System | DNS, the host proxy | the admin of the publish host | Its reputation: a phishing or malware site under it can get the domain blocklisted, for every site on it ([deployed pages](threat-model-deployed-pages.md)) |
| The Nextcloud servers | System | the Nextcloud hosts | their admins | publish-worker sends each a request per download and callback; they are where content and status come from |
| Publish service availability | System | publish, RabbitMQ, publish-worker | – | A full queue or a worker that hangs delays every site's build |

## Other

| Asset | Type | Where it lives | Who holds it | Gives whoever has it |
| --- | --- | --- | --- | --- |
| `RABBITMQ_PASSWORD` | Secret | `.env`, publish's and publish-worker's environment | publish, publish-worker | Put any `BuildJob` on `q.builds`, past [publish's checks](threat-model-build-process.md#inputs) (see below) |
| `POSTGRES_PASSWORD` | Secret | `.env`, publish's and publish-worker's environment | publish, publish-worker, Postgres | Read and change every `static_site` entry: slug ownership, status, build ids |
| `SENTRY_DSN` | Secret | `.env`, both environments | publish, publish-worker | Send events to the Sentry project |

publish and publish-worker share one RabbitMQ user and one Postgres user.

publish-worker does not check a `BuildJob` again: it uses `static_site_id`, `build_id` and `slug`
as directory names as they arrive
([JobWorkspace](https://github.com/nextcloud-publish/publish-worker/blob/main/src/Job/JobWorkspace.php)).
publish is the only check
([StaticSiteController](https://github.com/nextcloud-publish/publish/blob/main/src/Controller/StaticSiteController.php)),
so write access to `q.builds` is write access to the paths publish-worker writes and deletes.
