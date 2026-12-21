# Troubleshooting

The examples below target the source-built local stack. For an immutable
deployment, use `compose.yaml` with its reviewed deployment environment.

Start with a small evidence set:

```bash
docker compose -f compose.dev.yaml ps
docker compose -f compose.dev.yaml logs --tail=200 app nginx queue scheduler python-worker db redis
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
docker compose -f compose.dev.yaml exec app php artisan about
```

Redact tokens, credentials, customer data, public IP addresses and provider
identifiers before sharing logs.

## Web page does not open

- Confirm `nginx` and `app` are healthy.
- Check that `APP_PORT` is not already in use.
- Use `http://localhost:8101` for the default development stack; its nginx
  listener is HTTP even though some legacy local configuration uses a test
  HTTPS hostname.
- Check `nginx` logs for upstream or asset errors.

## Application is unhealthy

The application waits for PostgreSQL and Redis. Check their health first. A
password changed in `.env` does not change an existing PostgreSQL volume's
original database password; update it deliberately or recreate only disposable
development data.

After configuration changes:

```bash
docker compose -f compose.dev.yaml exec app php artisan config:clear
docker compose -f compose.dev.yaml restart app queue scheduler
```

## Queue jobs do not run

- Confirm `queue` is running and connected to Redis.
- Compare `REDIS_QUEUE_RETRY_AFTER` with worker timeouts; it must exceed the
  longest legitimate job.
- Inspect failed jobs with `php artisan queue:failed`.
- Check the Python worker health and token before retrying a job.
- Reconcile provider state first; a timed-out request may still have changed
  infrastructure.

## Python worker is unhealthy

```bash
docker compose -f compose.dev.yaml exec python-worker python -c \
  "import json,urllib.request; print(json.load(urllib.request.urlopen('http://localhost:8000/health')))"
```

Check OpenTofu availability, mounted identity paths, `/dev/net/tun`,
`NET_ADMIN`, and whether the app/worker token values match. Do not expose port
8000 to diagnose it remotely.

## Database migration fails

Stop and preserve the error and database state. Do not repeatedly rerun a
partially destructive migration. Confirm the target code version, free disk,
PostgreSQL version/extensions and migration status. Restore an isolated copy
and reproduce there before changing production.

## Login users or existing data appear to be missing

Do not seed, reset or delete volumes until confirming which PostgreSQL volume
is attached. An empty login database commonly means Compose selected a new
volume rather than damage to the previous one.

```bash
docker inspect intelliconops-dev-db-1 --format \
  '{{range .Mounts}}{{if eq .Destination "/var/lib/postgresql/data"}}{{.Name}}{{end}}{{end}}'
docker volume ls --format '{{.Name}}' | grep '^intelliconops.*_postgres_data$'
```

If the stable default is absent and exactly one legacy development volume is
available, `python3 scripts/dev_up.py` discovers it. Otherwise select the
intended volume explicitly:

```bash
python3 scripts/dev_up.py --database-volume NAME
```

After verifying the data, persist the choice as `POSTGRES_VOLUME_NAME=NAME` in
the ignored `.env`. Never attach one PostgreSQL volume to two running database
containers. See [Database lifecycle and persistence](DATABASE_LIFECYCLE.md).

## Backup fails or will not decrypt

- Confirm `pg_dump` is installed in the app image.
- Check database connectivity and free space in application storage.
- Confirm the configured backup disk is writable.
- For decryption failures, confirm the matching `APP_KEY`/previous keys are
  present. Do not rotate keys without a retained-key recovery plan.

## Embeddings do not return results

- Confirm the Ollama service is running and the pinned model is installed.
- Check the generation, dimensions and preprocessing profile match stored
  vectors.
- Confirm query, embedding and hybrid feature flags and rollout scopes.
- Confirm the knowledge item classification is eligible.
- Treat lexical fallback as expected behavior during provider outage or an
  ineligible request, not necessarily as data loss.

## Resetting a local demonstration

If no data needs to be preserved:

```bash
docker compose -f compose.dev.yaml down -v
python3 scripts/dev_up.py --database-volume intelliconops-dev_postgres_data --build
```

This irreversibly deletes all named volumes for that Compose project. Never use
it on a production or shared installation. The explicit volume selection
prevents a surviving legacy volume from being adopted during an intentional
fresh reset.
