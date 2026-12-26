# Contributing

## Development

Use the root `compose.dev.yaml` stack for local development:

```bash
cp .env.example .env
# Set unique local secrets and SEED_PASSWORD in .env.
python3 scripts/dev_up.py --build
```

The launcher creates and seeds a fresh database when needed, reuses the stable
database on later starts, and supports `--database-volume NAME` for an existing
Docker volume. It refuses to guess when multiple legacy databases are present.

Run the smallest relevant checks before opening a pull request:

```bash
cd app && ./vendor/bin/pint --test && php artisan test
cd worker && python3 -m pytest -q
docker compose -f compose.dev.yaml config -q
python3 scripts/check_markdown_links.py
```

## Contributions

- Keep changes focused and add a regression test for behavior changes.
- Do not commit secrets, private endpoints, operator inventories or production
  configuration.
- Keep third-party dependencies compatible with the Apache-2.0 licence.
- Use signed commits or verified GitHub commits when possible.

## Commit sign-off

Contributions use the Developer Certificate of Origin process. Sign off every
commit to certify that you have the right to submit it under the project
licence:

```bash
git commit -s -m "type: concise description"
```

The sign-off adds a `Signed-off-by` trailer matching the commit author. Do not
submit employer-owned, generated, adapted or third-party material unless you
have the necessary rights and identify its origin in the pull request.

By submitting a contribution, you certify that it is your original work or that
you have the right to contribute it and agree to license it under Apache-2.0
under the inbound-equals-outbound contribution terms.
