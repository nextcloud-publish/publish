Runs publish, Postgres and publish-worker with Docker Compose on one host, behind a reverse proxy on
that host that terminates TLS.

## 0. Check the requirements

- Docker with [Compose v2](https://docs.docker.com/compose/install/).
- A reverse proxy on the host, such as nginx, with a TLS certificate for one host name. It serves
  the API at `/` and the published sites at `/sites/`; step 3 has an
  [nginx example](#3-configure-the-host-proxy).
- Optional: a GlitchTip or Sentry project per service, and outbound access to it.

## 1. Get the files

The images come from GHCR. The host needs three files from the repo's `docker/` folder:

```bash
mkdir -p publish/nginx && cd publish
```

```bash
base=https://raw.githubusercontent.com/nextcloud-publish/publish/main/docker
wget $base/compose.yaml $base/.env.example
wget -P nginx $base/nginx/default.conf
```

All later commands run in this folder.

`sites/` holds the published sites, `logs/` the log files. Both app containers run as uid `10001`:

```bash
mkdir -p sites logs/publish logs/publish-worker
```

```bash
sudo chown -R 10001:10001 sites logs
```

## 2. Fill in `.env`

```bash
cp .env.example .env
```

Set the four required values at the top. The comments in the file say how to generate them;
the optional values below them have their defaults.

## 3. Configure the host proxy

The API goes to `nginx-fpm-gateway` on `127.0.0.1:PUBLISH_PORT`, the published sites are files in `sites/`.
nginx example; replace `publish.example.org`, the certificate paths and `/path/to/publish`:

```nginx
server {
  listen 443 ssl http2;
  listen [::]:443 ssl http2;
  server_name publish.example.org;

  ssl_certificate /etc/nginx/certificates/publish.example.org/fullchain.pem;
  ssl_certificate_key /etc/nginx/certificates/publish.example.org/privkey.pem;

  # Build requests are small JSON documents
  client_max_body_size 64k;
  keepalive_timeout 10;

  proxy_set_header X-Forwarded-For    $proxy_add_x_forwarded_for;
  proxy_set_header Host               $host;
  proxy_set_header X-Forwarded-Host   $host;
  proxy_set_header X-Forwarded-Proto  $scheme;
  proxy_set_header X-Real-IP          $remote_addr;
  proxy_http_version 1.1;

  proxy_hide_header Strict-Transport-Security;
  add_header Strict-Transport-Security "max-age=31536000; includeSubDomains" always;
  proxy_hide_header X-Content-Type-Options;
  add_header X-Content-Type-Options "nosniff" always;
  proxy_hide_header X-Frame-Options;
  add_header X-Frame-Options "SAMEORIGIN" always;
  proxy_hide_header Referrer-Policy;
  add_header Referrer-Policy "same-origin" always;

  location /sites/ {
    alias /path/to/publish/sites/;
  }

  # Only the endpoints of publish; scans such as /wp-admin never reach the app
  location ~ ^(/health|/auth-verification|/static-sites(/[A-Za-z0-9-]+)?)$ {
    proxy_pass http://127.0.0.1:8080;
  }

  location / {
    return 404;
  }
}
```

nginx passes the `Authorization` header on unchanged; another proxy must do the same. A new route
in publish needs a new entry in the endpoints `location`.

The proxy's user must be able to read `sites/`. publish-worker writes it with `0755` for
directories and `0644` for files.

## 4. Start the stack

```bash
docker compose up -d
```

All services should be `running`, `nginx-fpm-gateway` and `postgres` also `healthy`:

```bash
docker compose ps
```

## 5. Connect Nextcloud

In Nextcloud, admin settings → Collectives → "Publish feature":

| Field | Value |
| --- | --- |
| Static site generator URL | `https://publish.example.org` |
| Static site generator token | `PUBLISH_API_TOKEN` from `.env` |

"Test connection" calls `/auth-verification`, which answers `200` only for the right token. A
`401` means the token differs from `PUBLISH_API_TOKEN`, and publish logs `Rejected API token`.


## 6. Update

Read the [CHANGELOG](https://github.com/nextcloud-publish/publish/blob/main/CHANGELOG.md) of
the new release first; it lists the steps a release needs by hand, such as a new value in `.env`.

```bash
docker compose pull
```

```bash
docker compose up -d
```

`publish` applies the database migrations of the new release when it starts; `docker compose logs
publish` shows them. A failed migration stops the container, and `docker compose ps` shows it
restarting.

`publish-worker` uses the same database with the same user: it takes the builds from the queue and
sets the site's `static_site.status` after each. It owns no schema, so update publish first, then the worker.

nginx in `nginx-fpm-gateway` resolves `publish` only when it starts. When `up -d` recreated `publish`, restart
`nginx-fpm-gateway`, or the API answers `502`:

```bash
docker compose restart nginx-fpm-gateway
```

To stay on one release instead of `latest`, set `PUBLISH_IMAGE` and `PUBLISH_WORKER_IMAGE` in `.env`,
e.g. `ghcr.io/nextcloud-publish/publish:1.2.3`. Both images have these tags:

| Tag | Points to |
| --- | --- |
| `latest` | the newest release |
| `1`, `1.2` | the newest release of that major or minor version (no `0` during 0.x) |
| `1.2.3` | one release |
| `main` | the newest build of `main` |
| `<branch>` | the newest build of a pull request from that branch; `/` becomes `-` |
| `sha-<commit>` | the build of one commit |
