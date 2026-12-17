## Attack vectors

### Code running inside the browser

- Content-Security-Policy:
  - as a response header: done in the sample nginx config in Deploy publish
  - also as a `<meta>` tag in every page ssg-library writes, so a page served without the header still has one. A `<meta>` CSP cannot set `frame-ancestors` or `sandbox` and does not cover attachments opened directly, so it adds to the header and does not replace it
  - `integrity` hashes on the `<script>` tags of `theme.js` and `nav.js`, and the same hashes in the CSP, so the browser runs only these two files
- Limit or disable JS:
  - `sandbox allow-scripts` in the CSP: pages run as an opaque origin, so a script cannot use Nextcloud's cookies or storage, also when served on the Nextcloud origin
  - serve only `theme.js` and `nav.js` under `/sites/`
  - or no JS at all: theme toggle and mobile menu in CSS only, then `script-src 'none'`
- Cookie tossing: a page on the same site as Nextcloud can set cookies that the browser sends to Nextcloud
  - best: serve the sites on another site than Nextcloud; at least: another origin. Done in Deploy publish
- Warn admins about bad setups in the Collectives admin settings: same site or same origin as Nextcloud, missing or weak CSP, no `nosniff` or HSTS, `http`

### Code running inside the builder

#### Resource exhaustion

- Build rate limiting:
  - one build per site at once: done, publish answers `409` while the site's last operation is pending
  - a stale build can be replaced: done, after `PENDING_TIMEOUT_SECONDS`
  - limit builds per minute, in publish and in Collectives
- Quota, set per collective in the Collectives admin settings:
  - number of static sites and size of a static site
  - also limits how many slugs one collective can hold (slug squatting)
- Markdown that is expensive to parse, e.g. many opening block quotes or deep nesting. Check it when Collectives bundles the archive and again in publish-worker:
  - limit the Markdown size
  - limit the nesting depth
  - limit the number of pages
  - limit tar ball size
- Worker resilience:
  - stop a stuck build after a time limit
  - memory and CPU limits for the publish-worker containers



### Auth

- An API key per Nextcloud server instead of one shared `PUBLISH_API_TOKEN`:
  - publish stores which key created a site, and a key can update or delete only its own sites
  - each key has its own allowed origins, so `content_download_url` and `callback_status_url` must point to that Nextcloud
  - a leaked key exposes only that Nextcloud's sites, and can be replaced without touching the other servers
  - one place for the keys is `ALLOWED_NEXTCLOUD_ORIGINS`: each origin gets its key, so a Nextcloud's origin and key are configured together
- `static_site_id` and `build_id` work as a secret: whoever knows both can act on an existing site, e.g. send a status callback to Nextcloud. As UUIDv7 they are hard to guess (74 random bits, the rest is a timestamp), but they are not marked as secrets, so they can end up in logs, URLs or the UI later because nobody knows they need protecting.
  - mark them as secrets: document it where they are created and used, and keep them out of logs and the UI
  - or add a separate random secret for these actions, which is one more value to store and pass along
