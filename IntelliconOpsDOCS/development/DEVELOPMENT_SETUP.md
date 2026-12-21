# Development setup

## Docker workflow

The recommended contributor workflow uses Docker so PHP, PostgreSQL, Redis,
Python and infrastructure-tool versions match the project images.

```bash
git clone <your-fork-url> intelliconops
cd intelliconops
cp .env.example .env
# Set unique local secrets and SEED_PASSWORD in .env.
python3 scripts/dev_up.py --build
```

On first use, the launcher creates the stable PostgreSQL volume, waits for
migrations and seeds the local demonstration accounts. On later runs it reuses
the existing volume and does not seed over existing data. It automatically
adopts one discoverable legacy IntelliconOps PostgreSQL volume when the stable
default is absent. If several candidates exist, it stops and requires an
explicit choice:

```bash
python3 scripts/dev_up.py --database-volume intelliconops-v1_postgres_data
```

Persist a non-default choice as `POSTGRES_VOLUME_NAME` in the ignored `.env`.
Run with `--build` only when images need rebuilding; an ordinary restart is:

```bash
python3 scripts/dev_up.py
```

The full selection order, immutable-release behavior and recovery cautions are
documented in [Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md).

The application source is bind-mounted, so PHP edits are visible immediately.
When dependencies or Dockerfiles change, rebuild the affected image.

## Front-end assets

Run the Vite development server in `app/` when working on views or styles:

```bash
cd app
npm install
npm run dev
```

For a production asset check, run `npm run build`.

## Tests and quality checks

Application:

```bash
docker compose -f compose.dev.yaml exec app php artisan test
docker compose -f compose.dev.yaml exec app ./vendor/bin/pint --test
docker compose -f compose.dev.yaml exec app composer analyse
docker compose -f compose.dev.yaml exec app composer audit
```

Worker tests require the development/test Python dependencies. In a local
Python 3.12 virtual environment:

```bash
python3.12 -m venv .venv
. .venv/bin/activate
pip install -r worker/requirements.txt -r worker/requirements-test.txt
pytest worker/tests
```

Run focused tests while iterating, then the complete relevant suites before a
pull request. Do not weaken authorization, approval or safety assertions to
make a test pass.

## Repository layout

| Path | Contents |
| --- | --- |
| `app/` | Laravel application, migrations, views and tests |
| `worker/` | FastAPI provider/automation worker and tests |
| `deploy/docker/` | Canonical development and release image definitions |
| `automation/ansible/` | Managed-host configuration and playbooks |
| `automation/opentofu/` | Versioned OpenTofu modules |
| `scripts/` | Maintainer and validation utilities |
| `IntelliconOpsDOCS/` | Public-facing documentation source |

Private deployment automation is not part of this public repository. New public
documentation, code and CI must remain independent of private operator paths
and deployment configuration.

## Database changes

Create forward-compatible Laravel migrations and test both an empty database
and an upgrade from the previous schema. Never edit a migration already
included in a release. Avoid destructive schema changes unless a documented
backup, compatibility window and rollback path exist.

## Security while developing

- Use the mock provider unless real-cloud behavior is the subject of the test.
- Use sandbox accounts and least-privilege identities for integration tests.
- Never commit `.env`, cloud credentials, private keys, state or real customer
  data.
- Use reserved example domains and synthetic addresses in fixtures/docs.
- Treat logs, screenshots and test artifacts as potential secret sources.
