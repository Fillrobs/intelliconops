# Production preparation

> **Status:** This is a hardening checklist for operators evaluating the
> candidate. A generally supported production release and public image set do
> not yet exist.

## Required design

- Terminate TLS at a maintained reverse proxy or load balancer.
- Publish only HTTPS. Keep PHP-FPM, the worker, PostgreSQL and Redis private.
- Set `APP_ENV=production`, `APP_DEBUG=false`, a canonical HTTPS `APP_URL`, and
  secure session cookies.
- Use immutable, digest-pinned images from a trusted registry. Never deploy a
  floating `latest` tag.
- Generate independent random values for the database password, worker token,
  IaC artifact key, Laravel application key and signing keys.
- Store secrets outside the repository and restrict the deployment environment
  file to the service administrator.
- Run migrations as a deliberate release step after a verified backup, not as
  an uncontrolled side effect on every replica.
- Preserve the installation's stable `COMPOSE_PROJECT_NAME` and
  `POSTGRES_VOLUME_NAME` across releases; verify the resolved volume before
  migrations.

The checked-in immutable `compose.yaml` implements part of this boundary: it
requires digest-pinned `APP_IMAGE`, `WEB_IMAGE`, `WORKER_IMAGE`, `DB_IMAGE` and
`REDIS_IMAGE` values, publishes nginx only on the host's private loopback
interface at `localhost:${WEB_PORT:-8202}`, does not publish PostgreSQL or
Redis, has no source bind mounts and sets
`RUN_MIGRATIONS=false`. It still requires a reverse proxy, operator-managed
secrets, digest-pinned images, backups, monitoring and a separately controlled
migration step.

## Domains and TLS

Create one application hostname, point it at the reverse proxy and obtain a
certificate from a trusted issuer. Redirect HTTP to HTTPS and configure HSTS
only after HTTPS is proven on every required hostname. Forward the original
scheme and client address through trusted proxies.

Do not expose the worker health endpoint, PostgreSQL or Redis through public
DNS or host-wide listening ports.

## Identity and access

- Remove or disable seeded demonstration users.
- Configure OIDC against a tested identity provider when central identity is
  required; map groups to the least-privilege IntelliconOps role.
- Require individual administrator identities. Do not share accounts.
- Use short-lived or workload identities for cloud access where available.
- Review permission elevation, API token and webhook use regularly.

## Worker isolation

The automation worker runs high-impact tools and may hold cloud identities, SSH
keys and access to IaC state. It runs without Linux capabilities by default.
Managed WireGuard connectivity additionally requires the
`compose.wireguard.yaml` override, which runs the worker as root and grants
`NET_ADMIN` plus `/dev/net/tun`.
Place a WireGuard-enabled worker on a dedicated host or tightly controlled
container boundary, restrict egress, mount credentials read-only and deny
private targets by default. Enabling `AUTOMATION_ALLOW_PRIVATE_TARGETS` is an
explicit network trust decision.

## First administrator

Do not use the development demo seeder in a deployment. Run
`intelliconops:bootstrap-admin` once after the initial migration, with an
installation-specific email and a password supplied interactively or through a
short-lived protected environment file. The command refuses to run after an
administrator exists and records an audit event without recording the password.

## Data and recovery

- Put PostgreSQL and application storage on monitored durable disks.
- Copy encrypted backups to a separate failure domain.
- Back up IaC state, automation keys and WireGuard configuration according to
  your recovery design.
- Test restoration on an isolated database before each release window.
- Define recovery-point and recovery-time objectives and alert when backups
  miss them.

See [Backup and restore](../operations/BACKUP_RESTORE.md).
Also review [Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md).

## Release gate

Before first exposure, record evidence for:

1. dependency, image, IaC and secret scans;
2. image provenance and digest verification;
3. a clean-host installation;
4. backup restoration and rollback;
5. least-privilege provider credentials;
6. log, health, disk and certificate-expiry monitoring; and
7. an incident owner and vulnerability-reporting route.
