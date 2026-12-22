# Quick start

This procedure runs the source-built local demonstration. It uses the mock
cloud provider, so it does not need cloud credentials and cannot create real
cloud resources through the seeded account.

## 1. Check the prerequisites

Install Git, Python 3.10 or newer, Docker Engine (or Docker Desktop with WSL2)
and Docker Compose v2. Allocate at least 4 CPU cores, 8 GiB RAM and 20 GiB free
disk for a comfortable local evaluation. See
[Requirements](REQUIREMENTS.md) for the current support boundary.

## 2. Configure the stack

From the repository root:

```bash
cp .env.example .env
```

Edit `.env` and set unique values for at least:

```dotenv
APP_KEY=base64:<base64-encoded-32-byte-key>
DB_PASSWORD=<long-random-password>
INTELLICONOPS_WORKER_TOKEN=<different-long-random-token>
INTELLICONOPS_IAC_ARTIFACT_KEY=<different-long-random-key>
SEED_PASSWORD=<unique-local-demo-password>
```

Generate independent values with a cryptographically secure password manager
or random generator. For `APP_KEY`, encode 32 random bytes as base64 and retain
the `base64:` prefix. The key is required to decrypt application data and
encrypted backups, so preserve it in the installation's secret store.

When `APP_KEY` is left empty during local development, the application
entrypoint creates the ignored `app/.env` file and generates a key on first
start. Production environments must supply an explicit `APP_KEY`.

Never commit `.env`. The example values and Compose fallbacks are development
placeholders, not safe shared credentials.

## 3. Start and seed

```bash
docker compose -f compose.dev.yaml config -q
python3 scripts/dev_up.py --build
docker compose -f compose.dev.yaml ps
```

The launcher selects a stable PostgreSQL volume. If it does not exist, Compose
creates it, the application applies migrations, and the launcher seeds the demo
accounts after the stack is healthy. Existing volumes are reused without
re-seeding, so restarts and source upgrades preserve local data.

To select an existing database volume explicitly, use
`--database-volume NAME`, or set `POSTGRES_VOLUME_NAME=NAME` in `.env`. When the
stable default is absent, one legacy IntelliconOps PostgreSQL volume is adopted
automatically; multiple candidates require an explicit selection.

See [Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md)
before adopting, restoring or deleting a volume.

Open <http://localhost:8101>. Sign in with one of the following local accounts
and the `SEED_PASSWORD` you selected:

| Role | Email |
| --- | --- |
| Administrator | `admin@intelliconops.test` |
| VM owner | `owner@intelliconops.test` |
| Group member | `member@intelliconops.test` |
| Viewer | `viewer@intelliconops.test` |

These accounts are only for the local demonstration. Do not seed them into a
production installation.

## 4. Complete the safe first workflow

This workflow exercises request, preflight, review, approval, queued execution
and verification without cloud credentials or AI.

1. Sign in as `member@intelliconops.test` with the `SEED_PASSWORD` you selected.
2. Open **Virtual machines** and choose **Request VM**.
3. Select **Test Group · Local simulator**.
4. Use a unique hostname such as `evaluation-web-01`, select `sim-small`,
   leave the OS disk at its suggested value and use any descriptive image
   value, such as `ubuntu-24.04`.
5. Leave the public IP and baseline Ansible options off. Run **Preflight** and
   submit the build request. The job should stop at **Awaiting approval**.
6. Sign out, then sign in as `owner@intelliconops.test` with the same password.
7. Open **Jobs**, select the pending job and approve it.
8. Wait for the queue to process the job. The successful finish line is a
   **Succeeded** job with a running simulated VM and recorded job events.

If a command or label differs from this sequence, treat that as evaluation
feedback rather than guessing at an alternative private workflow. Capture the
exact screen, command and redacted error.

## 5. Check the installation

```bash
docker compose -f compose.dev.yaml ps
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
docker compose -f compose.dev.yaml logs --tail=100 app queue python-worker
```

Create and verify a first encrypted database backup:

```bash
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup create
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup list
```

## 6. Stop or remove the demonstration

Stop containers while keeping data:

```bash
docker compose -f compose.dev.yaml down
```

The containers stop, but the named database and other Docker volumes remain.
Restart with `python3 scripts/dev_up.py` and the existing evaluation data
should remain.

Destructive reset:

```bash
docker compose -f compose.dev.yaml down -v
```

This also deletes the Compose volumes and all local database, Redis, SSH,
WireGuard and OpenTofu state. Use it only when you intend to erase the
demonstration.

Before either command, preserve troubleshooting evidence:

```bash
docker compose -f compose.dev.yaml ps
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
docker compose -f compose.dev.yaml logs --tail=200 app queue python-worker
```

After a non-destructive stop, verify that named volumes still exist without
changing them:

```bash
docker volume ls --format '{{.Name}}' | grep '^intelliconops'
```

Do not use teardown commands on a shared, production or adopted-volume
installation. Confirm the Compose project and
[`POSTGRES_VOLUME_NAME`](../configuration/ENVIRONMENT_VARIABLES.md) first.

Restart without rebuilding or re-seeding:

```bash
python3 scripts/dev_up.py
```

## 7. Next steps

- Review [self-hosting](SELF_HOSTED.md) before changing the stack.
- Read [production preparation](PRODUCTION.md) before exposing any endpoint.
- Use [troubleshooting](../operations/TROUBLESHOOTING.md) if a service is not
  healthy.
