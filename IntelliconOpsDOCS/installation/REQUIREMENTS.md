# Requirements

## Current platform boundary

The public-preview candidate is developed and validated on Linux containers,
including Docker Engine inside Ubuntu on Windows 11 WSL2. Native Windows
containers are not supported. The release-validation evidence is currently for
`linux/amd64`; `linux/arm64` is not yet a supported release target even though
some bundled tools provide ARM64 builds.

### Checked-in runtime baseline — 19 December 2026

The flattened private source currently configures PHP 8.4.27 for the app,
Python 3.12 for the automation worker, Node.js 22 for the release asset build,
PostgreSQL 17 with pgvector, Redis 8 and nginx 1.29. The worker release image
pins OpenTofu 1.13.12, OpenSSH client 10.6p2 and AWS signing helper 1.8.7.

The release PHP, nginx and worker images run as unprivileged users. Release
services grant no Linux capabilities. The source-built development PHP services
retain only `CHOWN`, `DAC_OVERRIDE`, `FOWNER`, `SETGID` and `SETUID` to
bootstrap bind-mounted dependencies/permissions and let PHP-FPM switch to its
configured pool user; these capabilities are not used by the release images.
Operators that need managed
WireGuard connectivity must explicitly add
`compose.wireguard.yaml`; that overlay grants `NET_ADMIN` and `/dev/net/tun`.
It also runs only the worker as root because `wg-quick` must manage the
container network. Treat that overlay as a privileged internal execution
boundary.

A preliminary clean snapshot passed the locked Composer and production npm
audits and the Laravel and worker test suites. Older Phase 3.7 image scans are
historical evidence for different image IDs and must not be presented as the
final candidate result. Final-commit dependency, secret, image, IaC and SBOM
checks, release-snapshot validation and an independent clean-host installation
remain open. ARM64 is not yet qualified.

## Required software

| Component | Requirement |
| --- | --- |
| Git | A current version capable of cloning the repository |
| Python | Python 3.10 or newer for the safe development-stack launcher |
| Docker | Current supported Docker Engine or Docker Desktop |
| Compose | Docker Compose v2 with support for long-form `env_file` entries |
| Browser | A current Chromium, Firefox or Safari release |

Docker Compose v1 (`docker-compose`) is not supported. Use `docker compose`.

Contributors running components outside Docker need PHP 8.3 or newer (the
development image uses 8.4.27), Composer 2, Node.js 22/npm compatible with Vite
8, and Python 3.12 for worker development.

IntelliconAI UK Ltd knows of no separate paid software licence required to
build or operate the local open-source project. Docker Engine, Compose, Git,
the configured runtimes and the checked-in open-source dependencies are used
under their own licences. Docker Desktop, cloud providers, hosting and managed
AI services can have separate subscription, account or usage charges; users are
responsible for reviewing those external service terms.

## Host sizing

These are planning baselines for evaluation, not benchmark-derived capacity
guarantees:

| Use | CPU | Memory | Free disk |
| --- | ---: | ---: | ---: |
| Local mock-provider evaluation | 4 cores | 8 GiB | 20 GiB |
| Evaluation with local Ollama embeddings | 4–8 cores | 12 GiB | 30 GiB plus model storage |
| Small production candidate | 4 cores | 8–16 GiB | 50 GiB plus backups and IaC state |

Actual production sizing depends on job concurrency, audit retention, database
growth, model choice and backup retention. Monitor rather than relying on these
starting values.

## Network requirements

The host needs outbound HTTPS access while images and dependencies are built.
Real provider automation additionally needs the relevant cloud APIs and, when
post-provisioning is enabled, a verified route from the worker to managed
hosts. Keep PostgreSQL, Redis and the Python worker on private Docker networks;
publish only the web proxy.

Documentation uses `x.x.x.x` where an operator must provide an IPv4 address.
The surrounding instructions identify whether the required value is a private
host address, a public address, or a loopback address. Never copy IntelliconOps
development or deployment addresses into the example; substitute an address
owned and assigned by the installer.

The default worker does not receive `/dev/net/tun` or `NET_ADMIN`. Add
`compose.wireguard.yaml` only when managed WireGuard connectivity is required.
For example:

```bash
docker compose -f compose.yaml -f compose.wireguard.yaml --env-file release.env up -d
```

Treat that capability as privileged access to the host network boundary.

## Disk and persistence

Back up all state-bearing volumes, not just the database:

- PostgreSQL data;
- application private storage and encrypted backups;
- OpenTofu state and plugin cache policy;
- automation SSH material; and
- WireGuard configuration.

Redis is used for queues and cache. Its loss can interrupt or duplicate
in-flight work even when durable application records remain in PostgreSQL.

Record the installation's `POSTGRES_VOLUME_NAME` with operational inventory and
backup metadata. The development and immutable Compose definitions provide
stable defaults so a restart or newly extracted release does not silently
select an empty database. See
[Database lifecycle and persistence](../operations/DATABASE_LIFECYCLE.md).
