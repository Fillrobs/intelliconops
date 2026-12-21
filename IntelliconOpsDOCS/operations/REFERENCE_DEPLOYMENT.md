# Reference deployment: WSL2 development and a Linux production host

This reference explains the topology used to exercise the release process
without publishing private hostnames, addresses or credentials. It is an
example, not a universal production prescription.

## Development workstation

The development environment uses Windows 11, WSL2 Ubuntu and Docker. The
source-built Compose project runs the web application, queues, worker,
PostgreSQL and Redis locally. A test hostname can be resolved only on the
workstation, while `localhost:8101` remains the simplest smoke-test endpoint.

Development selects `compose.dev.yaml` explicitly. The Compose project name is
`intelliconops-dev`; application source is bind-mounted and PostgreSQL is
forwarded to host port `5434` unless `DB_PORT_FORWARD` is changed.
The stable development database volume is
`intelliconops-dev_postgres_data`; the checked-in launcher creates it on first
use and reuses it on later starts.

Source code is bind-mounted for rapid iteration. Real provider credentials are
not required for the seeded simulator. When real integration testing is
necessary, it uses separate sandbox cloud scope and credentials.

## Production host

The production-shaped environment uses a dedicated Linux host at a hosting
provider. Only the reverse proxy is reachable from the internet. Application,
queue, scheduler, worker, PostgreSQL and Redis traffic remains on private
container networks.

Production-shaped deployments differ from development in four important ways:

- images are immutable and selected by digest;
- source is not bind-mounted;
- PostgreSQL is not published on a host port;
- migrations are a deliberate release step.

The checked-in `compose.yaml` represents this immutable shape. It requires
digest-pinned app, web and worker images, binds nginx to loopback port `8202` by
default, and leaves TLS termination to an operator-managed reverse proxy.
Its project and PostgreSQL volume names are stable across release directories;
operators preserve or explicitly override them during upgrades.

Persistent database and application data live on monitored storage. Encrypted
backups are copied away from the host. Worker identities, SSH material,
WireGuard configuration and OpenTofu state are mounted separately with
restrictive permissions.

## Optional AI host

A separate private Linux host may run Ollama. It is not an application staging
server. The app reaches it only over an approved private path, and the endpoint
is not internet-accessible. The model revision and application embedding
generation remain pinned together.

## Promotion flow

```text
feature branch -> CI -> reviewed main -> local release rehearsal
               -> explicit production approval -> digest-pinned deployment
               -> migrations/health checks -> operator verification
```

Development success does not authorize production promotion. The operator
records source commit, image digests, database backup, migration result and
post-deployment health for each release.

## Deliberately excluded details

Hostnames, private or public IP addresses, provider account IDs, registry
credentials, SSH keys, private deployment scripts and incident artifacts are
not part of a public reference deployment. Where an operator must provide an
address, public documentation uses `x.x.x.x` and labels it as public or private.
Replace it with an address assigned to your own installation according to your
network plan, threat model and recovery design.
