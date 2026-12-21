# Database lifecycle and persistence

IntelliconOps stores durable application records in PostgreSQL. In a Compose
installation, two names are involved:

- `DB_DATABASE` is the PostgreSQL database inside the server; and
- `POSTGRES_VOLUME_NAME` is the Docker volume containing the PostgreSQL data
  directory.

Changing the database volume can make an installation appear empty even when
its original data still exists in another Docker volume. A source checkout,
directory rename or release extraction must therefore retain a stable volume
identity.

## Development first start

Copy the environment template, set unique local secrets and provide a private
`SEED_PASSWORD`, then run:

```bash
cp .env.example .env
python3 scripts/dev_up.py --build
```

When no selected volume exists, the launcher:

1. creates `intelliconops-dev_postgres_data`;
2. starts PostgreSQL and the application;
3. waits for application migrations and service health; and
4. seeds the four local demonstration accounts once.

The demonstration seeder is development-only. Immutable deployments create an
installation-specific administrator instead.

## Normal development restart

Use the launcher without `--build`:

```bash
python3 scripts/dev_up.py
```

It reuses the selected volume, applies forward migrations through the normal
application startup, and does not seed over existing users or data.

The selection order is deliberately conservative:

1. `--database-volume NAME`;
2. a non-default `POSTGRES_VOLUME_NAME` in the process environment or `.env`;
3. the stable `intelliconops-dev_postgres_data` volume when it exists;
4. one discoverable legacy development volume named
   `intelliconops*_postgres_data`; or
5. a new stable default volume.

Staging and production-named volumes are never adopted automatically. When
more than one legacy development candidate exists, the launcher stops instead
of guessing.

## Select an existing development database

List candidate volumes without opening their contents:

```bash
docker volume ls --format '{{.Name}}' | grep '^intelliconops.*_postgres_data$'
```

Select one for a single start:

```bash
python3 scripts/dev_up.py --database-volume intelliconops-v1_postgres_data
```

After confirming the correct users and data, persist that choice in the
ignored `.env`:

```dotenv
POSTGRES_VOLUME_NAME=intelliconops-v1_postgres_data
```

Do not attach one PostgreSQL data volume to two running database containers.
The launcher refuses a volume already attached to another running container.
The configured `DB_PASSWORD` must also match the password used when the volume
was first initialised.

## Immutable releases

The immutable stack has the stable Compose project name `intelliconops` and
defaults to the volume `intelliconops_postgres_data`. These names do not depend
on the directory containing an extracted release.

Keep these values unchanged in the protected release environment file during
an upgrade:

```dotenv
COMPOSE_PROJECT_NAME=intelliconops
POSTGRES_VOLUME_NAME=intelliconops_postgres_data
```

To adopt or restore a differently named volume, change
`POSTGRES_VOLUME_NAME` deliberately before migrations. Confirm the resolved
configuration and the volume's existence:

```bash
docker compose -f compose.yaml --env-file release.env config --volumes
docker volume inspect intelliconops_postgres_data
```

On a genuinely new immutable installation, pull images and run migrations
before creating the first administrator. On an existing installation, take and
verify an off-host backup before applying migrations. Never run the development
demo seeder against an immutable deployment.

## Backups are still required

A stable volume prevents accidental selection of an empty database; it does
not replace backups. Preserve:

- encrypted PostgreSQL backups and the application keys required to decrypt
  them;
- the protected release environment, including the selected volume name;
- application private storage;
- IaC state, automation keys and WireGuard state; and
- the image digests and source release needed for recovery.

Test restoration into an isolated volume before relying on a backup.

## Destructive reset

`docker compose down` keeps named volumes. `docker compose down -v` deletes the
volumes declared by that Compose project and must not be used as a routine
restart command.

For an intentionally disposable local reset, first create and verify a backup
copied outside the Compose volumes, then remove the development volumes and
force selection of the fresh default:

```bash
docker compose -f compose.dev.yaml down -v
python3 scripts/dev_up.py --database-volume intelliconops-dev_postgres_data --build
```

This operation cannot recover deleted data. If an installation unexpectedly
shows no users, inspect and select existing volumes before deleting anything.
