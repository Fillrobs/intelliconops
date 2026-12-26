# scripts/

Helper scripts for the IntelliconOps repository. Unless noted, run them from the
repository root; do not assume a particular user's home directory.

---

## `check_markdown_links.py`

Checks repository-local links in tracked Markdown documentation while ignoring
external URLs, anchors, mail links, code blocks and generated dependency or
vendor directories. It has no third-party dependencies:

```bash
python3 scripts/check_markdown_links.py
```

---

## `dev_up.py`

Starts the source-built development stack while preserving database identity:

```bash
python3 scripts/dev_up.py --build  # first clone or forced image rebuild
python3 scripts/dev_up.py          # normal restart; no rebuild or re-seed
```

The script uses `POSTGRES_VOLUME_NAME` from `.env` when configured. Otherwise
it reuses `intelliconops-dev_postgres_data`, discovers one legacy
`intelliconops*_postgres_data` volume when the stable default is absent, or
creates a fresh volume. It refuses to guess when multiple legacy volumes exist.
Staging and production-named volumes are excluded from automatic discovery.

Select and optionally persist a specific existing database:

```bash
python3 scripts/dev_up.py --database-volume intelliconops-v1_postgres_data
# Then add POSTGRES_VOLUME_NAME=intelliconops-v1_postgres_data to the ignored .env.
```

New volumes are migrated by the application and seeded once with the private
`SEED_PASSWORD`. Existing volumes are migrated but never automatically seeded
over. `--seed` is an explicit recovery option; `--no-seed` creates only the
schema.

---

## `phpunit`

Runs the Laravel test suite inside the Docker `app` container of the
`compose.dev.yaml` stack. It forwards any PHPUnit arguments and pre-configures the testing
environment (in-memory SQLite, sync queue, array cache/session/mail), so tests
are isolated and deterministic.

```bash
./scripts/phpunit                                   # full suite
./scripts/phpunit --filter=test_runner_fans_out      # one test
./scripts/phpunit tests/Feature/AutomationWorkflowRunServiceTest.php   # one file
```

This is also the command the VS Code _"PHPUnit Test Explorer"_ extension runs
(see `.vscode/settings.json`).

---

## `safe-down.sh`

Stops the stack safely **without deleting database volumes**:

1. Creates a tagged database backup (`artisan intelliconops:backup create`).
2. Exports workflow/blueprint definitions (`artisan export:definitions --pretty`).
3. Runs `docker compose -f compose.dev.yaml down` with no `-v`, so all named
   volumes persist.

```bash
./scripts/safe-down.sh
```

> ⚠️ Never run `docker compose -f compose.dev.yaml down -v` — it wipes the database volume.

Restart afterwards with:

```bash
python3 scripts/dev_up.py
```

---

## `azure_verify.py`

Read-only verification of the Azure resources a deployment requires (role
assignment, VM-size availability, VNet/subnet). It uses your Azure CLI
credentials and changes nothing in the subscription.

Prerequisites:

```bash
python3 -m venv .venv && . .venv/bin/activate
pip install -r scripts/requirements-azure.txt
az login
```

Run:

```bash
python3 scripts/azure_verify.py \
  --subscription-id <subscription-id> \
  --resource-group <resource-group> \
  --vnet <vnet-name> \
  --subnet <subnet-name> \
  --location <location> \
  --vm-size <vm-size> \
  --service-principal-object-id <object-id>
```

### Discovering the values

```bash
# Subscription id
az account show --query id -o tsv

# VNet name (and its subnets)
az network vnet list -g <resource-group> -o table
az network vnet subnet list -g <resource-group> --vnet-name <vnet-name> -o table

# Service principal object id — list SPs with a role assignment on the subscription
az role assignment list \
  --scope /subscriptions/<subscription-id> \
  --include-inherited \
  --query "[?principalType=='ServicePrincipal'].{name:principalName, objectId:principalId, role:roleDefinitionName}" \
  -o table
```

### Example

Use identifiers from an isolated Azure development subscription:

```bash
python3 scripts/azure_verify.py \
  --subscription-id <subscription-id> \
  --resource-group <resource-group> \
  --vnet <virtual-network> \
  --subnet <subnet> \
  --location <azure-region> \
  --vm-size <vm-size> \
  --service-principal-object-id <service-principal-object-id>
```

## `requirements-azure.txt`

Pinned Python dependencies for `azure_verify.py`. Install once per virtualenv
with the command above.

## `package_release.py`

Builds a deterministic Linux AMD64 Compose bundle from a clean, exact-HEAD
Git commit after supplying a version and five digest-pinned candidate images:

```bash
python3 scripts/package_release.py \
  --version 1.0.0-rc.1 \
  --source-commit <40-character-commit> \
  --app-image ghcr.io/fillrobs/intelliconops-candidate-app@sha256:<digest> \
  --web-image ghcr.io/fillrobs/intelliconops-candidate-web@sha256:<digest> \
  --worker-image ghcr.io/fillrobs/intelliconops-candidate-worker@sha256:<digest> \
  --database-image pgvector/pgvector@sha256:<digest> \
  --redis-image docker.io/library/redis@sha256:<digest>
```

The output archive includes only the reviewed release Compose files, public
documentation, licences/notices and a secret-empty environment template. It
contains `release-manifest.json` and `SHA256SUMS`; the archive has a separate
`.sha256` release asset. Exact-image SPDX SBOMs are attached as release assets.
Secrets and source trees are not included. The command verifies that each
image provides a Linux AMD64 manifest and exports bundle inputs from the named
Git commit rather than the working filesystem.

## Publish a release from GitHub CLI

The tag-triggered `Release` workflow is the publication path. Release tags are
created only from commits whose protected-branch CI passed. It builds and
publishes the three Linux AMD64 candidate
images, pushes registry attestations, creates SPDX SBOMs, fails when an
IntelliconOps-owned image has fixable high or critical vulnerabilities,
records upstream database and Redis findings as review evidence, packages the
exact tagged commit, attests the package and evidence, and creates the GitHub
Release.

After the release workflow and its environment approval have been merged to
`main`, verify the candidate commit, then publish it from a clean worktree:

```bash
release=v1.0.0-rc.1
release_sha=<40-character-tested-commit>
gh run list --repo Fillrobs/intelliconops --workflow CI --branch main --limit 1
git rev-parse --verify "${release_sha}^{commit}"
git tag -s "$release" "$release_sha"
git push origin "$release"
gh run list --repo Fillrobs/intelliconops --workflow Release --limit 5
gh run watch --repo Fillrobs/intelliconops
```

The `release` environment must require owner approval before the publication
job runs. Do not approve it until the exact candidate images, clean-host
installation, recovery evidence, upstream vulnerability reports and release
documentation have been reviewed.

After the workflow completes, verify the public endpoint and assets:

```bash
gh release view "$release" --repo Fillrobs/intelliconops
gh release download "$release" --repo Fillrobs/intelliconops --dir /tmp/intelliconops-release
(
  cd /tmp/intelliconops-release
  sha256sum --check ./*.sha256
)
```

Prereleases use
`https://github.com/Fillrobs/intelliconops/releases/tag/<tag>` for marketing
links. Do not use the `releases/latest` URL until a supported stable release
has been published and approved.
