# IntelliconOps wiki deployment

The wiki is an independent static site. It has no application volumes, database
access, credentials or shared private networks.

## Build and verify locally

```bash
python3 -m venv .venv-docs
. .venv-docs/bin/activate
python -m pip install --requirement requirements-docs.txt
python -m unittest scripts/test_build_wiki.py
python scripts/build_wiki.py
docker compose -f compose.wiki.yaml config -q
docker compose -f compose.wiki.yaml up -d --build
curl --fail http://127.0.0.1:8203/healthz
curl --fail --head http://127.0.0.1:8203/1.0.0-rc.1/
```

For the local HTTPS hostname, append
`deploy/wiki/Caddyfile.test.snippet` to the shared `_proxy/Caddyfile`, reload
the `intelliconai-dev-proxy` container, and add this Windows hosts entry:

```text
127.0.0.1 wiki.intelliconops.test
```

Then verify:

```bash
curl --fail --head https://wiki.intelliconops.test/1.0.0-rc.1/
```

## Publish to the OVH VPS

1. Build and tag the image from the reviewed repository commit:

   ```bash
   docker build \
     --file deploy/wiki/Dockerfile \
     --build-arg "WIKI_DOCS_COMMIT=$(git rev-parse HEAD)" \
     --tag ghcr.io/fillrobs/intelliconops-wiki:1.0.0-rc.1 \
     .
   ```

2. Push the image only after the strict build and disclosure review pass.
3. On the OVH VPS, deploy that immutable/digest-pinned image with
   `compose.wiki.ovh.yaml`. It joins the existing `intelliconai_public`
   network and exposes no host port.
4. Add the `wiki.intelliconops.com` block from
   `Caddyfile.production.snippet` to the OVH host's existing Caddyfile. For
   the OVH shared proxy, route to `intelliconops-wiki-wiki-1:8080` over the
   `intelliconai_public` network.
5. Validate and reload Caddy using the host's existing service/container
   command. For a typical containerised proxy:

   ```bash
   docker exec <caddy-container> caddy validate --config /etc/caddy/Caddyfile
   docker exec <caddy-container> caddy reload --config /etc/caddy/Caddyfile
   ```

6. Before relying on the public record, test the virtual host from the VPS:

   ```bash
   curl --resolve wiki.intelliconops.com:443:127.0.0.1 \
     --fail --head https://wiki.intelliconops.com/1.0.0-rc.1/
   ```

7. The Cloudflare record for `wiki.intelliconops.com` points directly to
   `57.129.142.149` with proxying disabled. Caddy must therefore obtain and
   renew the origin certificate itself, and ports 80 and 443 must reach this
   host. A Cloudflare origin-only certificate is not needed for this setup.
8. Verify the public TLS route, search, redirects, version path and 404 status.

## Rollback

Redeploy the previous digest-pinned wiki image and retain the same loopback
port and reverse-proxy configuration:

```bash
WIKI_IMAGE=ghcr.io/fillrobs/intelliconops-wiki@sha256:<previous-digest> \
  docker compose -f compose.wiki.ovh.yaml up -d
```

Do not roll back the application, database or their release configuration for a
wiki-only problem.
