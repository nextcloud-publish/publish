The project at scope extends the Nextcloud App "Collectives". Collectives lets Nextcloud users collect and manage shared knowledge in a markdown wiki like e.g. Notion. Our addition will enable users to easily generate static HTML out of a selectable set of collective (markdown) pages and have the static HTML site served under a custom slug and in the future also subdomain.

A static site is built in one of two ways, [described in detail here](architecture-options.md):

* **External building**: we've developed a PHP Symfony REST service, the "publish service", handling the lifecycle of CUD (Create, Update, Delete) operations for a given static site inside an external dockerized environment. It lets bigger Nextcloud deployments move building and serving out of Nextcloud. Several Nextcloud servers can share one publish service.
* **Internal building**: for small Nextcloud deployments, the Collectives app builds and serves the static site inside Nextcloud.

For the SSG (Static Site Generation) build process we wrote a vanilla PHP library based on league/commonmark, which both ways use.

## Who we build for

| Audience | Server access | Building | Serving |
| --- | --- | --- | --- |
| Managed Nextcloud instance | none | internal | PHP controller, same domain |
| Small self-hosted (home server, VM) | yes | internal | PHP controller, or proxy on the same or another domain |
| One bigger Nextcloud | yes | external, one publish instance | proxy, another domain |
| Several Nextcloud servers | yes | external, one publish instance for all (star) | proxy, another domain |

Another domain means not a subdomain of Nextcloud's domain: `cloud.example.com` and `publish.example.com` count as the same site.


## How it works: external building

The architecture options for external building are described in [External building](architecture-options.md#external-building-publish-service).

Here is an overview diagram of our current implementation:

<img width="1000" height="1568" alt="Publishing a collective (story + infrastructure)@1x" src="https://github.com/user-attachments/assets/2dd586d4-e370-4bfb-a9a0-d8aba0e184e0" />

<enter demo-day graphic here>

### 1. Content creation
This step happens inside Nextcloud Collectives. One or more people create a collective and add / edit / delete markdown pages and subpages. Over time a tree of markdown formatted content is being produced.

### 2. SSG initialisation
At some point people having access to a collective decide to publish the current state as a static website. They click the "Publish Website" button from the menu and enter some basic data necessary for the release

* The selection of pages to be rendered and published
* The page's title
* The page's slug (path appended to the base URL)

After submission a job is being enqueued inside Nextcloud which is responsible for gathering and wrapping the selected content into a tar.gz archive which is made available for download via a dedicated URL.

### 3. SSG process
In the current implementation the building of the markdown into a static site can be done only via our publish service and also serving the static HTML happens there. The API service takes the initial building request, validates the input payload and if successful places a job into the job queue (currently RabbitMQ as message broker, likely to be replaced with PostgreSQL). Also a database record is created which is used to keep track of the build status (pending || failed || published) and its id, build_id, slug, updatedAt.

An instance of publish-worker picks up the message from the queue and processes the markdown making use of our custom static site generation library. During this phase a lot is happening ([Threat model: build process](threat-model-build-process.md#inputs) lists the risks):

* preprocessing: the worker downloads the archive and unpacks it with `tar`, then rejects it if it has no `.md` file. `ssg-library` scans the folders into a page tree (ignoring symlinks and dotfiles), copies only allow-listed attachment types, cleans the Markdown (BOM, NUL bytes, line endings, invalid UTF-8) and converts Nextcloud's callout and multiline-table syntax to HTML.
* rendering: league/commonmark turns each page into HTML with server-side code highlighting, and HTMLPurifier then strips anything unsafe (scripts, external or root-relative embeds) since raw HTML is allowed in the Markdown. JavaScript from authors should never reach the output: `<script>` tags, event-handler attributes (`onclick=…`) and `javascript:` links are removed by HTMLPurifier, and attachments that run as script in a browser (`.js`, `.html`, `.svg`) are not copied. The only JS on a published page is the library's own `theme.js` and `nav.js` (light/dark toggle, mobile menu). The library wraps each page in a theme layout (`wiki` or `topnav`) with navigation and writes it as `<slug>/index.html`.

### 4. HTML delivery
The built static site is placed into a single folder that is bind-mounted from the host system into the worker and served by nginx at `<publish base URL>/<slug>/`. [Threat model of deployed pages](threat-model-deployed-pages.md#deliver-content-under-another-origin) covers the serving. All status notifications to Nextcloud Collectives are sent by publish-worker, which has access to the internet and is also able to perform database operations.

You can find an in-depth description of steps 1-3 here: https://github.com/nextcloud-publish/publish/wiki/How-it-works

## How it works: internal building

_This is planned._ The architecture is described in [Internal building](architecture-options.md#internal-building-nextcloud-job-queuing).

Steps 1 and 2 are the same as for external building, except that the background job does not create an archive.

### 3. SSG process
The background job passes the selected pages directly to ssg-library, with the same theme and `render_options`. Preprocessing and rendering are the same as for external building, without the download and `tar`. The job runs inside Nextcloud, with Nextcloud's rights.

### 4. HTML delivery
The built site is written to a folder in Nextcloud's data directory. Visitors reach it either through a PHP controller in Collectives, on the Nextcloud domain, or through the proxy, which the admin points at the folder, on the Nextcloud domain or another domain, not a subdomain of it. [Threat model of deployed pages](threat-model-deployed-pages.md#deliver-content-under-same-subdomain) covers the serving.
