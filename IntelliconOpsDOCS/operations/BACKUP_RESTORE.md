# Backup and restore

IntelliconOps includes an Artisan command that creates an SQL-format
PostgreSQL dump, encrypts it with Laravel's encryption service and writes it to
the configured backup filesystem disk.

The commands below target the source-built local stack. For an immutable
deployment, use `compose.yaml` with the deployment's reviewed `--env-file` and
the exact image variables instead of `compose.dev.yaml`.

## Create, list and verify

```bash
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup create
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup list
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup verify
```

To verify one file:

```bash
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup verify \
  --file=intelliconops-YYYY-MM-DD_HHMMSS.sql.enc
```

Verification confirms that a file can be decrypted and resembles a PostgreSQL
dump. It is not a full recovery test. Restore regularly into an isolated
database and run application checks.

Record `POSTGRES_VOLUME_NAME` with the backup metadata. A verified dump is not
useful if a recovery procedure starts the application against a different,
empty volume. See [Database lifecycle and persistence](DATABASE_LIFECYCLE.md).

## Schedule and retention

The scheduler creates a backup daily at 02:30 application time and prunes at
03:00. `BACKUP_RETENTION_DAYS` defaults to seven. The `scheduler` service must
be continuously running for these tasks to execute.

Manual pruning:

```bash
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup prune --retention=30
```

## Restore

Restoration is destructive. Quiesce web writes, the queue and scheduler first,
and take a copy of the current database even when it is damaged.

```bash
docker compose -f compose.dev.yaml stop nginx queue scheduler
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup restore \
  --file=intelliconops-YYYY-MM-DD_HHMMSS.sql.enc
docker compose -f compose.dev.yaml exec app php artisan migrate:status
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
docker compose -f compose.dev.yaml start queue scheduler nginx
```

The interactive command asks for confirmation. `--force` is intended for a
reviewed, non-interactive recovery procedure and should not be used casually.
Before restoring, confirm `docker compose ... config --volumes` resolves to the
intended isolated or production volume.

A release-candidate rehearsal must verify more than decryption:

1. create a baseline backup;
2. add a uniquely named post-backup row or artifact;
3. restore with services quiesced;
4. confirm the post-backup record is absent;
5. run migration status and the doctor command; and
6. resume services and verify login/worker health.

## Encryption-key dependency

Backups are encrypted through Laravel `Crypt`, which depends on `APP_KEY` (or
an applicable previous key). Losing that key makes retained backups
undecryptable. Protect it separately from the backup data, tightly restrict
access and test key-recovery instructions.

## What the database backup does not contain

Also protect and test recovery of:

- application private files and generated artifacts;
- OpenTofu state;
- automation SSH keys;
- WireGuard configuration;
- deployment configuration and public verification keys; and
- external object-storage data referenced by the application.

Redis should not be treated as the only copy of durable work. During recovery,
reconcile in-flight jobs and provider state before re-enabling consumers.

## Off-host copies

The local backup disk resides with application storage and does not protect
against host loss. Copy encrypted backup files and their metadata to immutable
or versioned storage in another failure domain. Apply retention there as well
as in the application.
