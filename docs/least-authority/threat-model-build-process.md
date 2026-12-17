

This page lists each input of a build request, the risks while publish and publish-worker process
it, and the measures in place. Assets at risk are described on the [Assets](assets.md) page.

For each CRUD action, Collectives collects the user input, creates a tar archive with the content (and later also CSS and template code), and sends a CRUD call to the publish REST API. The API validates it and enqueues a job. A publish worker then downloads the archive, extracts it, renders the static site and places it. The status is then reported back to the Collectives API.

## Where builds run

publish-worker runs as an unprivileged user in its container ([Dockerfile][worker-dockerfile]).
The same process runs `tar` and the renderer on users' content, holds `RABBITMQ_PASSWORD` and
`POSTGRES_PASSWORD`, and can write every site in `sites/`. The
[isolated architecture](architecture-options.md#isolated-architecture) separates them.

Code links point to `main`, and ssg-library to the `0.4.0` that publish-worker installs.


[controller]: https://github.com/nextcloud-publish/publish/blob/main/src/Controller/StaticSiteController.php
[entity]: https://github.com/nextcloud-publish/publish/blob/main/src/Entity/StaticSite.php
[worker-services]: https://github.com/nextcloud-publish/publish-worker/blob/main/config/services.yaml
[extractor]: https://github.com/nextcloud-publish/publish-worker/blob/main/src/Job/ArchiveExtractor.php
[worker-dockerfile]: https://github.com/nextcloud-publish/publish-worker/blob/main/docker/Dockerfile
[sitebuilder]: https://github.com/nextcloud-publish/ssg-library/blob/0.4.0/src/SiteBuilder.php
[converter]: https://github.com/nextcloud-publish/ssg-library/blob/0.4.0/src/MarkdownConverter.php

## Inputs

| Input | Comes from | Ends up in | Risk | Measure | Notes |
| --- | --- | --- | --- | --- | --- |
| `slug` | User input, Collectives UI | directory `sites/<slug>/`, the site's URL | Path traversal; overwrite or delete another site | publish allows `[A-Za-z0-9_-]{1,128}` ([`SAFE_ID`][controller]); unique across sites ([`StaticSite`][entity]); a create binds the slug to the `static_site_id`, and an update or delete uses the stored slug | Checked only in publish: publish-worker trusts the queue and does not check again |
| `title` | User input, Collectives UI | `<title>` and `<h1>` of every page | HTML injection | publish allows 1–200 characters ([`MAX_TITLE_LENGTH`][controller]); ssg-library escapes it with `htmlspecialchars()` ([`e()`][sitebuilder]) | – |
| `static_site_id`, `build_id` | Generated in the Collectives backend | directories `builds/<build_id>/`, the `static_site` entry | Path traversal | publish allows UUIDv7 only ([`validateUuidV7()`][controller]) | Checked only in publish: publish-worker trusts the queue and does not check again |
| `content_download_url` | Generated in the Collectives backend | publish-worker's download | SSRF: fetching internal services with the worker's network access | publish allows only `http` and `https` URLs whose origin is listed in `ALLOWED_NEXTCLOUD_ORIGINS` ([`validateUrl()`][controller], [publish#59](https://github.com/nextcloud-publish/publish/issues/59)); publish-worker follows no redirects | – |
| `callback_status_url` | Generated in the Collectives backend | publish-worker's `PATCH` | SSRF | publish allows only `http` and `https` URLs whose origin is listed in `ALLOWED_NEXTCLOUD_ORIGINS` ([`validateUrl()`][controller], [publish#59](https://github.com/nextcloud-publish/publish/issues/59)); publish-worker follows no redirects | – |
| `render_options` | Generated in the Collectives backend | ssg-library's theme | Unexpected options | ssg-library accepts the key `theme` only, with the values `wiki` and `topnav` ([`parseRenderOptions()`][sitebuilder]) | – |
| Archive (tar.gz) | Created in the Collectives backend | extracted to `builds/<build_id>/` | Path traversal, symlinks to files outside, decompression bomb, full disk | `tar -xzf` with GNU tar's defaults, which strip a leading `/` and skip members containing `..` ([`ArchiveExtractor`][extractor]); ssg-library skips symlinks and dotfiles, and copies attachments only with an allow-listed extension, no SVG or HTML ([`isPlainFile()`, `ATTACHMENT_EXTENSIONS`][sitebuilder]); the build directory is removed after the build | No limit on download size, extracted size or file count; `ArchiveExtractor` adds no checks of its own |
| Markdown pages | Selected in the Collectives UI; title and content written by the collective's members; bundled in the archive | the HTML of the published pages | Stored XSS: script in a page runs for every visitor | CommonMark with raw HTML allowed and unsafe links refused, then HTMLPurifier: removes scripts, event handlers and `javascript:` URLs, blocks external resources, adds `rel="nofollow"` ([`MarkdownConverter`][converter]) | HTMLPurifier is the only filter in the build, as ssg-library's [security model](https://github.com/nextcloud-publish/ssg-library#security-model) describes; the Content-Security-Policy on the published pages is described in [Threat model of deployed pages](threat-model-deployed-pages.md#mitigations) |
| User CSS, own templates (feature request) | User input, Collectives UI; bundled in the archive | the published pages | CSS can restyle or overlay a page and leak data through URLs; a template is code that runs in the build or in the browser | – | Needs a design before it is built |
