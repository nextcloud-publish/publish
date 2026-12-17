## Deliver content under another origin
_This is the current implementation (with [external building](architecture-options.md#external-building-publish-service))_

The static HTML is served by a webserver on the same host the build runs on, under a sibling subdomain of the Nextcloud instance: build requests go to `https://publish.example.com`, pages are served under `https://publish.example.com/sites/<slug>`, and Nextcloud lives at `https://cloud.example.com`. These are different origins but the same site: subdomains of one domain (`example.com`) count as one site. A script on a page of `publish.example.com` can set cookies for `example.com` that the browser sends to Nextcloud, and requests between the two count as same-site, so `SameSite` cookies don't protect Nextcloud.

### Mitigations

* All Nextcloud cookies (session, remember-me and `__Host-` marker cookies) are scoped to `cloud.example.com`, so the browser never sends them to `publish.example.com` and scripts on published pages cannot read them.
* JavaScript entering the rendered HTML is an edge case: an attacker would need to bypass `HTMLPurifier`, and attachments that browsers execute (`.js`, `.html`, `.svg`) are not published.
* The [sample nginx config](https://github.com/nextcloud-publish/publish/wiki/Deploy-publish#4-configure-the-host-proxy) sends with every page a `Content-Security-Policy` with `script-src 'self'`, so browsers refuse inline scripts, event handlers, `javascript:` links and scripts from other origins, and `X-Content-Type-Options: nosniff`, so they won't run attachments as scripts.
* It also sends HSTS, `X-Frame-Options`, `Referrer-Policy`, a `Permissions-Policy` that blocks camera, microphone and location, and `Cross-Origin-Opener-Policy: same-origin`, so a page opened from Nextcloud cannot reach the window that opened it.
* It serves the sites only to `GET` and `HEAD`, follows no symlinks in `sites/` and hides the nginx version.
* [Deploy publish](https://github.com/nextcloud-publish/publish/wiki/Deploy-publish#4-configure-the-host-proxy) recommends serving the sites on another domain than Nextcloud, e.g. `publish.example.org` and not `publish.example.com` for `cloud.example.com`.
* Publishing is off by default: an admin enables it per collective in the admin settings, so the admin decides which collectives to trust, and sets a quota for each.
* The Collectives admin settings warn when the sites are served on the same site as Nextcloud, when a published page has no or a weak CSP, lacks `X-Content-Type-Options` or HSTS, or runs over `http`.

We want to discuss with you which attack paths remain here and how we can increase our mitigation measures.

## Deliver content under same (sub)domain
_This is a planned implementation (with [internal building](architecture-options.md#internal-building-nextcloud-job-queuing))_

Probably the bigger problem: we are adding an internal building option in Nextcloud. Static sites are then built within and served via Nextcloud, i.e. under the same origin as the Nextcloud instance (e.g. `https://cloud.example.com/…`). That removes both the build and the serving separation described above:

* **Serving**: a published page and Nextcloud share one origin. A script that gets into a page (an `HTMLPurifier` bypass is still required) runs with the visitor's Nextcloud session and can act as that user, including admin functions if the visitor is an admin.
* **Building**: the build code runs with Nextcloud's own privileges (configuration with database credentials and secrets, data directory) instead of in an isolated worker container, so a bug there hits Nextcloud directly. ssg-library handles the pages as described in [Threat model: build process](threat-model-build-process.md).

One question decides what this setup looks like and which mitigations are available: does the Nextcloud administrator control the webserver configuration (own server or VM), or is it a [managed instance](nutshell.md#who-we-build-for) without server access (e.g. Hetzner managed service)? Without that access only Nextcloud itself can send security headers, so the pages would have to be served through Nextcloud rather than as static files.

### Mitigations

* With serving through the PHP controller, Collectives sends a strict `Content-Security-Policy`, `X-Content-Type-Options: nosniff` and `X-Frame-Options` with every page, so the headers are set on managed instances too.
* With serving through the proxy, a sample proxy configuration sets the same headers and serves the sites on another domain than Nextcloud, not a subdomain of it.
* Publishing is off by default: an admin enables it per collective in the admin settings, so the admin decides which collectives to trust, and sets a quota for each.
* The Collectives admin settings warn when the sites are served on the same origin or the same site as Nextcloud, when a published page has no or a weak CSP, lacks `X-Content-Type-Options` or HSTS, or runs over `http`. On the same origin, the warning tells the admin to let only trusted people publish.

We want to discuss with you the most likely attack paths that open up here and which mitigations are worth it.

This internal building and serving the static pages is targeting people that run/use very small Nextcloud setups (on home servers, one-click instances on Hetzner etc.). There the content is usually written by a small, trusted group. Still, every account that can edit a published static site and gets compromised can be a risk for the instance running our publish feature with internal building enabled.

Collectives warns admins about these risks in the admin settings, as listed above. How would you - as security-aware users of software - expect to be notified about potentially dangerous configurations you've set in a software? This is also one of our [discussion points](README.md#what-do-we-want-to-discuss).
