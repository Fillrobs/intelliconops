# Upgrading

> The public-preview upgrade path is not yet release-qualified. Rehearse these
> steps on a copy of production and use the instructions shipped with the exact
> version you are installing.

## Before the maintenance window

1. Read the changelog and release notes for every skipped version.
2. Confirm image/source provenance and record the current commit or digests.
3. Check database, application-storage and IaC-state capacity.
4. Create an encrypted backup and copy it to a separate failure domain.
5. Verify the backup and restore it into an isolated database.
6. Capture the current Compose configuration and migration status.

```bash
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup create
docker compose -f compose.dev.yaml exec app php artisan intelliconops:backup list
docker compose -f compose.dev.yaml exec app php artisan migrate:status
docker compose -f compose.dev.yaml config > compose.resolved.pre-upgrade.yml
```

The resolved configuration can contain sensitive values. Store it as a
restricted operational artifact and never commit it.

## Source-built evaluation stack

Stop new user activity and long-running automation before changing versions.
Then, from the checked-out target tag:

```bash
docker compose -f compose.dev.yaml build --pull
docker compose -f compose.dev.yaml up -d db redis
docker compose -f compose.dev.yaml stop nginx app queue scheduler python-worker
docker compose -f compose.dev.yaml run --rm app php artisan migrate --force
docker compose -f compose.dev.yaml up -d
docker compose -f compose.dev.yaml ps
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
```

Watch application, queue, scheduler and worker logs. Verify login, health,
permissions, a read-only provider action and backup creation before resuming
infrastructure changes.

## Immutable-image deployment

Pull and verify the exact target digests before the window. Run migrations as
a one-off application container, then replace services while keeping persistent
volumes. Do not mix application versions against a schema unless that overlap
is explicitly documented as compatible.

The checked-in immutable definition is selected explicitly and receives its
image references and secrets from the deployment environment:

Keep `COMPOSE_PROJECT_NAME=intelliconops` and the installation's existing
`POSTGRES_VOLUME_NAME` unchanged in the new release environment file. This
prevents a release extracted to a new directory from creating a parallel empty
database. Verify the resolved volume before the maintenance window. See
[Database lifecycle and persistence](DATABASE_LIFECYCLE.md).

```bash
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env config --volumes
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env config -q
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env pull
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env stop nginx app queue scheduler python-worker
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env run --rm app php artisan migrate --force
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env up -d
docker compose -f compose.yaml --env-file /etc/intelliconops/release.env ps
```

The environment file must provide digest-pinned `APP_IMAGE`, `WEB_IMAGE`,
`WORKER_IMAGE`, `DB_IMAGE` and `REDIS_IMAGE` values along with the required
secrets. Stop the public entry point and every application/worker process before
migration so no old-version service continues processing while the schema is
changing. Public images do not yet exist, so this remains a release-candidate
procedure.

## Failed-target recovery

Validate the target before replacing any running service:

```bash
docker compose -f compose.yaml --env-file release.env config -q
docker compose -f compose.yaml --env-file release.env pull
```

If `pull` or digest inspection fails, do not run `up`. The current containers
continue running and the previous known-good `release.env` remains the recovery
point. After correcting the target:

```bash
cp release.env.failed release.env
docker compose -f compose.yaml --env-file release.env config -q
docker compose -f compose.yaml --env-file release.env up -d
docker compose -f compose.yaml --env-file release.env exec app php artisan intelliconops:doctor
```

Keep the previous environment file and image digests until post-upgrade
database/worker checks pass. If containers were already replaced and the new
schema is incompatible, restore the verified pre-upgrade database and matching
image/storage set; restarting old containers alone does not reverse migrations.

## Rollback

Application rollback and database rollback are different operations. Rolling
containers back does not reverse a migration. If the old application is not
compatible with the new schema:

1. stop application, queue and scheduler processes;
2. preserve a forensic copy of the failed post-upgrade database;
3. restore the verified pre-upgrade database and matching application storage;
4. restore the prior image digests/configuration; and
5. verify health before accepting traffic.

A database restore discards writes made after the backup. Decide that tradeoff
explicitly; never run `migrate:rollback` blindly in production.
