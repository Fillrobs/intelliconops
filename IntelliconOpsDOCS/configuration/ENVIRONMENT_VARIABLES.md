# Environment variables

Copy `.env.example` to `.env` for the source-built `compose.dev.yaml` stack.
Values in `.env` override its development defaults. Never commit live secrets.

The immutable `compose.yaml` stack is configured separately. It requires image
references and secret values through shell variables or an `--env-file`; it
does not use the development fallbacks as a safe deployment configuration.

This reference covers IntelliconOps-specific and deployment-critical settings.
Laravel also supports its standard logging, mail, cache and filesystem
variables; those retain framework semantics unless noted here.

## Core deployment

| Variable | Default | Purpose |
| --- | --- | --- |
| `APP_NAME` | `IntelliconOps` | Display name |
| `APP_ENV` | `local` in `compose.dev.yaml`; `production` in `compose.yaml` | Runtime environment |
| `APP_DEBUG` | `true` in development; `false` in release | Detailed errors; must be `false` when exposed |
| `APP_URL` | `https://app.intelliconops.test` in development; `http://localhost` release fallback | Canonical external URL; set an HTTPS URL for deployment |
| `APP_KEY` | None | Laravel encryption key; required outside the development image flow |
| `APP_TIMEZONE` | `Europe/London` | Application and scheduler timezone |
| `APP_PORT` | `8101` | Development web port on the host |
| `WEB_PORT` | `8202` | Immutable-stack loopback web port |
| `RELEASE_SHA` | `dev` | Deployed source/release identifier |
| `RELEASE_ENV_FILE` | `/etc/intelliconops/release.env` | File loaded into immutable app, queue and scheduler containers |
| `COMPOSE_PROJECT_NAME` | `intelliconops` for the immutable stack | Stable release-stack identity across extracted release directories |
| `APP_IMAGE` | None | Required digest-pinned app image for `compose.yaml` |
| `WEB_IMAGE` | None | Required digest-pinned web image for `compose.yaml` |
| `WORKER_IMAGE` | None | Required digest-pinned worker image for `compose.yaml` |
| `DB_IMAGE` | None | Required digest-pinned pgvector/PostgreSQL image for `compose.yaml` |
| `REDIS_IMAGE` | None | Required digest-pinned Redis image for `compose.yaml` |
| `RUN_MIGRATIONS` | `false` in `compose.yaml` | Immutable deployments run migrations as a separate release step |

## Database, Redis and sessions

| Variable | Default | Purpose |
| --- | --- | --- |
| `DB_HOST` | `db` | PostgreSQL host |
| `DB_PORT` | `5432` | PostgreSQL container port |
| `DB_PORT_FORWARD` | `5434` | Development-only host port |
| `DB_DATABASE` | `intelliconops` | Database name |
| `DB_USERNAME` | `intelliconops` | Database user |
| `DB_PASSWORD` | Development placeholder | Database password; required and secret |
| `POSTGRES_VOLUME_NAME` | `intelliconops-dev_postgres_data` in development; `intelliconops_postgres_data` in release | Stable Docker volume name; set explicitly to adopt or restore an existing database |
| `DB_SSLMODE` | Driver default | PostgreSQL TLS mode for an external database |
| `REDIS_HOST` | `redis` | Redis host |
| `REDIS_PORT` | `6379` | Redis port |
| `REDIS_PASSWORD` | None | Redis authentication value |
| `QUEUE_CONNECTION` | `redis` | Laravel queue backend |
| `REDIS_QUEUE_RETRY_AFTER` | `1200` | Seconds before an unacknowledged job is retried |
| `CACHE_STORE` | `redis` | Application cache backend |
| `SESSION_DRIVER` | `database` | Session backend |
| `SESSION_SECURE_COOKIE` | Framework default | Set true behind HTTPS |

`POSTGRES_VOLUME_NAME` selects storage, while `DB_DATABASE` selects the logical
database inside PostgreSQL. Keep the volume name stable across restarts and
release directories. Development users should normally start through
`python3 scripts/dev_up.py`, which creates a missing volume, discovers one safe
legacy development volume, and refuses ambiguous choices. See
[Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md).

## Worker and infrastructure automation

| Variable | Default | Purpose |
| --- | --- | --- |
| `INTELLICONOPS_WORKER_URL` | `http://python-worker:8000` | Internal FastAPI worker URL |
| `INTELLICONOPS_WORKER_TOKEN` | Development placeholder | Shared app-to-worker bearer token |
| `INTELLICONOPS_WORKER_TIMEOUT` | `900` | Worker request timeout in seconds |
| `INTELLICONOPS_IAC_ARTIFACT_KEY` | Development placeholder | Key protecting IaC artifacts/state |
| `IAC_PLAN_TTL_MINUTES` | `30` | Approval lifetime for a generated plan |
| `ANSIBLE_REMOTE_USER` | `intelliconops` | Default managed-host user |
| `ANSIBLE_PRIVATE_KEY_FILE` | Stack path | SSH key path inside the worker |
| `AUTOMATION_ALLOW_PRIVATE_TARGETS` | `false` recommended | Allow automation to RFC1918/private targets |
| `AZURE_ADMIN_USERNAME` | `intelliconops` | Provisioned Azure VM administrator name |
| `AZURE_ADMIN_SSH_PUBLIC_KEY` | Empty | Public key installed on new Azure VMs |
| `WIREGUARD_PEER_OCTET` | Environment-dependent | Last octet reserved for the worker tunnel peer |
| `AWS_CONFIG_DIR` | `./.local/aws-cli` in development | Host directory mounted read-only for AWS CLI configuration |
| `AWS_IDENTITY_DIR` | `./.local/aws` in development; `/etc/intelliconops/aws-identity` in release | Development mounts this directory at `/workspace/aws`; release mounts it for Roles Anywhere identity files |
| `AWS_SSH_KEY_DIR` | `/etc/intelliconops/aws` in release | Release host directory for AWS SSH material; the development stack uses its `AWS_IDENTITY_DIR` mount instead |

Cloud credentials should normally be configured through the application’s
encrypted administration path or workload identity, not global environment
variables.

## Backups and private artifacts

| Variable | Default | Purpose |
| --- | --- | --- |
| `BACKUP_DISK` | `backups` | Laravel filesystem disk used for backups |
| `BACKUP_DRIVER` | `local` | Backup filesystem driver |
| `BACKUP_RETENTION_DAYS` | `7` | Automatic retention; `0` disables pruning |
| `BACKUP_VERIFY_AFTER_CREATE` | `true` | Decrypt and structurally check new backups |
| `AI_DAY2_ARTIFACT_DRIVER` | `local` | Storage driver for generated evidence |
| `AI_DAY2_ARTIFACT_RETENTION_DAYS` | `30` | Evidence retention |
| `AI_DAY2_ARTIFACT_USER_QUOTA_BYTES` | `104857600` | Per-user evidence quota |
| `AI_DAY2_ARTIFACT_MAX_PER_OPERATION` | `5` | Maximum artifacts stored per operation |
| `AI_DAY2_GIT_REPOSITORY` | Empty | Optional worktree used for immutable source evidence |

Local backups are encrypted using application-managed cryptographic material.
Preserve the application key/previous keys needed to decrypt retained data and
store recovery material separately from the backup itself.

## Knowledge retrieval and embeddings

| Variable | Default | Purpose |
| --- | --- | --- |
| `KNOWLEDGE_QUERY_SERVICE_ENABLED` | `false` | Enable the governed knowledge query service |
| `KNOWLEDGE_EMBEDDING_ENABLED` | `false` | Enable semantic embedding retrieval |
| `KNOWLEDGE_HYBRID_ENABLED` | `false` | Combine lexical and semantic results |
| `KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES` | Empty | `global` and/or comma-separated RBAC group IDs |
| `KNOWLEDGE_EMBEDDING_GENERATION` | `fixture-v1` | Registered model generation |
| `KNOWLEDGE_OLLAMA_BASE_URL` | `http://ollama-embeddings:11434` | Ollama endpoint |
| `KNOWLEDGE_OLLAMA_CONNECT_TIMEOUT` | `2` | Connection timeout in seconds |
| `KNOWLEDGE_OLLAMA_TIMEOUT` | `20` | Inference timeout in seconds |
| `KNOWLEDGE_EMBEDDING_CIRCUIT_FAILURES` | `3` | Consecutive provider failures before opening the circuit |
| `KNOWLEDGE_EMBEDDING_CIRCUIT_COOLDOWN` | `30` | Circuit-breaker cooldown in seconds |
| `KNOWLEDGE_EMBEDDING_TABLESPACE` | Empty | Optional PostgreSQL tablespace for vectors |
| `KNOWLEDGE_EMBEDDING_LEASE_SECONDS` | `300` | Embedding job lease |
| `KNOWLEDGE_EMBEDDING_MAX_ATTEMPTS` | `3` | Maximum generation attempts |
| `KNOWLEDGE_EMBEDDING_RETRY_BACKOFF` | `60` | Retry delay in seconds |

Neither checked-in Compose definition currently creates `ollama-embeddings`.
The default hostname works only when an operator supplies that service on a
private network; otherwise set a private endpoint reachable from the app.

The lower-level model, revision, dimension, distance and preprocessing
overrides exist for deterministic test fixtures. Production operators should
select a reviewed generation rather than composing an unregistered one from
individual overrides.

## AI-assisted authoring

| Variable | Default | Purpose |
| --- | --- | --- |
| `WORKFLOW_AUTHORING_URL` | Empty | Controlled workflow-proposal gateway |
| `WORKFLOW_AUTHORING_TOKEN` | Empty | Gateway bearer token |
| `WORKFLOW_AUTHORING_MODEL` | Empty | Requested model identifier |
| `DEEPSEEK_API` | Empty | Legacy DeepSeek API key |
| `DEEPSEEK_API_URL` | `https://api.deepseek.com` | DeepSeek-compatible endpoint |
| `DEEPSEEK_MODEL` | Empty | DeepSeek-compatible model |

## OIDC

| Variable | Default | Purpose |
| --- | --- | --- |
| `OIDC_ENABLED` | `false` | Enable OIDC sign-in |
| `OIDC_CLIENT_ID` | Empty | Client identifier |
| `OIDC_CLIENT_SECRET` | Empty | Client secret |
| `OIDC_BASE_URL` | Empty | Provider/issuer base URL |
| `OIDC_REDIRECT_URI` | `/auth/oidc/callback` | Registered callback path or URL |
| `OIDC_SCOPES` | `openid,profile,email,groups` | Comma-separated scopes |
| `OIDC_GROUP_CLAIM` | `groups` | Claim containing group names |
| `OIDC_GROUP_MAP` | `{}` | JSON object mapping groups to roles |
| `OIDC_BUTTON_LABEL` | `Sign in with SSO` | Login button text |

## Definition promotion

| Variable | Default | Purpose |
| --- | --- | --- |
| `PROMOTION_REQUIRE_SIGNATURE` | `false` | Reject unsigned definition bundles |
| `PROMOTION_SIGNING_PRIVATE_KEY` | Empty | Base64 raw Ed25519 private key for trusted exporters |
| `PROMOTION_SIGNING_PUBLIC_KEY` | Empty | Base64 raw Ed25519 verification key |
| `PROMOTION_LOCK_SECONDS` | Application default | Promotion concurrency lock duration |

Keep the private key only on the trusted exporter. Production consumers need
only the public key.

## Development-only seeding

`SEED_PASSWORD` is required by `DemoSeeder`. It creates four known local email
addresses with the supplied password and must never be set or run in a real
production database.

After changing application variables in a running container, clear cached
configuration and restart affected long-running processes:

```bash
docker compose -f compose.dev.yaml exec app php artisan config:clear
docker compose -f compose.dev.yaml restart app queue scheduler
```
