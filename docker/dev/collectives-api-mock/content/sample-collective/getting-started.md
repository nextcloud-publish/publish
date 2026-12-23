# Getting started

A leaf page: a plain `.md` file sitting next to the collective's `Readme.md`.
It renders to `getting-started/index.html`.

1. Bring the stack up with `docker compose -f docker/dev/compose.yaml up --build`.
2. `POST /static-sites` at the API on port 8080.
3. Follow the build with `docker compose -f docker/dev/compose.yaml logs -f publish-worker`.

The rendered site lands under `SITES_DIR/<slug>` and is served read-only on
port 8081.
