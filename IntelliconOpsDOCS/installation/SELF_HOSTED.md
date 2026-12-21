# Self-hosted Docker installation

IntelliconOps currently provides a source-built Compose stack for development
and evaluation. It is the fastest way to inspect the candidate, but it is not
a hardened production bundle or a supported public release.

## Stack contents

The root `compose.dev.yaml` starts:

| Service         | Purpose                                                 |
| --------------- | ------------------------------------------------------- |
| `nginx`         | Web entry point on `APP_PORT` (default `8101`)          |
| `app`           | Laravel/PHP-FPM application and migrations              |
| `queue`         | Long-running Laravel jobs                               |
| `scheduler`     | Scheduled discovery, drift, backup and maintenance jobs |
| `python-worker` | Authenticated provider and OpenTofu execution service   |
| `db`            | PostgreSQL 17 with pgvector                             |
| `redis`         | Queue and cache backend                                 |

There is no Ollama service in the current public-candidate Compose files. An
operator enabling embeddings must provide a separately managed private Ollama
endpoint.

## Install

Follow the [quick start](QUICK_START.md), then record the exact source commit
and image digests used by the installation. Use unique secrets and keep the
`.env` file readable only by the deployment administrator.

The development stack mounts source code into the application containers and
publishes PostgreSQL to `DB_PORT_FORWARD`. Those choices are convenient for
development and should be removed from a production topology.

## Persistent data

Named Compose volumes preserve database, Redis, automation and IaC state over
container replacement. List the resolved names with:

```bash
docker compose -f compose.dev.yaml config --volumes
docker volume ls --filter label=com.docker.compose.project=intelliconops-dev
```

Do not manually edit the IaC or WireGuard volumes while jobs are running.
The development database defaults to the stable
`intelliconops-dev_postgres_data` name. `python3 scripts/dev_up.py` reuses it,
creates and seeds it when absent, or safely selects a legacy volume. Set
`POSTGRES_VOLUME_NAME` in the ignored `.env` to pin a non-default choice.
See [Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md)
for discovery rules, explicit selection and destructive-reset cautions.

## Optional embeddings

Run Ollama on a separately managed host or in an operator-supplied private
container topology, then configure `KNOWLEDGE_OLLAMA_BASE_URL` with an endpoint
reachable from the application containers. Connecting Ollama does not enable
semantic retrieval: model identity, data classification and rollout scope must
also be approved. See [AI providers](AI_PROVIDERS.md).

## Real cloud providers

The seeded account uses the simulator. Before adding a real provider:

1. create a dedicated, least-privilege cloud identity;
2. constrain its subscriptions, projects, accounts and regions;
3. store runtime credentials through the administration UI or an external
   secret mechanism, never in Git;
4. verify routes and host keys before enabling private-target automation; and
5. test approvals, cost limits and teardown in a sandbox account.

## Production

Do not expose the source-built stack directly to the internet. Follow the
[production preparation checklist](PRODUCTION.md). The public release process
publishes immutable-image deployment instructions with the public preview
bundle. Treat `v1.0.0-rc.1` as a candidate release and do not expose it to an
unreviewed production environment.

The checked-in `compose.yaml` already describes the intended immutable topology:
digest-pinned image variables, no source bind mounts, no database host port and
a web listener bound to the host's private loopback interface on
`localhost:${WEB_PORT:-8202}`. It is a release input, not a replacement for the
local quick start. The release uses public digest-pinned images, and migrations
remain a deliberate external release step.

## Immutable release candidate

Copy `release.env.example` outside the repository or to a deployment-specific
file with mode `0600`. Replace every placeholder with installation-specific
values and digest-pinned image references. Keep `RELEASE_ENV_FILE` pointed at
that same host file path so Compose can inject the operator settings into each
container. Do not commit the resulting file.

The immutable stack has the stable project name `intelliconops` and defaults
to `intelliconops_postgres_data`, so extracting a newer release in another
directory does not select a fresh database. To adopt or restore another volume,
set `POSTGRES_VOLUME_NAME` in `release.env` before running migrations. Confirm
the resolved selection first:

```bash
docker compose -f compose.yaml --env-file release.env config --volumes
docker volume inspect "$(grep '^POSTGRES_VOLUME_NAME=' release.env | cut -d= -f2-)"
```

Create the persistent stack and apply migrations:

```bash
docker compose -f compose.yaml --env-file release.env pull
docker compose -f compose.yaml --env-file release.env run --rm app php artisan migrate --force
```

Create the first administrator exactly once:

```bash
docker compose -f compose.yaml --env-file release.env run --rm app \
  php artisan intelliconops:bootstrap-admin \
  --email='owner@example.test' --name='Installation Owner'
```

The password is requested interactively and never stored in the repository.
After creating the administrator, remove
`INTELLICONOPS_ADMIN_BOOTSTRAP_PASSWORD` if it was temporarily supplied through
the environment.

Start and verify the stack:

```bash
docker compose -f compose.yaml --env-file release.env up -d
docker compose -f compose.yaml --env-file release.env ps
docker compose -f compose.yaml --env-file release.env exec app \
  php artisan intelliconops:doctor
```

Add `compose.aws-credentials.yaml` only for AWS Roles Anywhere/SSH identities and
`compose.wireguard.yaml` only for managed WireGuard connectivity. These optional
overrides fail closed unless the operator deliberately enables them.
