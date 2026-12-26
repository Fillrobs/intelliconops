# IntelliconOps documentation

IntelliconOps is a self-hosted cloud-operations control plane. It combines a
Laravel web application, an authenticated automation worker, PostgreSQL,
Redis, OpenTofu and optional AI-assisted knowledge retrieval in one auditable
workflow.

The current release candidate includes:

- role- and group-scoped access to infrastructure;
- approval-based virtual-machine and OpenTofu workflows;
- cloud discovery, drift detection, events and audit history;
- a local simulated provider for learning and evaluation;
- Azure, AWS and Google Cloud automation adapters; and
- optional, governed embedding retrieval through Ollama.

> **Release status:** `v1.0.0-rc.1` is available as a public preview. Its
> GitHub Release provides immutable images, a Linux AMD64 deployment bundle,
> checksums, SBOMs and provenance. This release candidate is not a generally
> supported production release; review its evidence and known limitations
> before deployment.

## Start here

- [Quick start](installation/QUICK_START.md) — run the local demonstration.
- [Requirements](installation/REQUIREMENTS.md) — host and Docker prerequisites.
- [Self-hosted installation](installation/SELF_HOSTED.md) — understand the
  source-built Docker deployment.
- [Production preparation](installation/PRODUCTION.md) — security and network
  decisions required before internet exposure.
- [AI providers](installation/AI_PROVIDERS.md) — local embeddings and optional
  authoring gateways.

## Configuration today

The repository has two Compose definitions with different purposes:

- `compose.dev.yaml` builds from source and is the supported local development
  and evaluation entry point. `python3 scripts/dev_up.py` is the normal start
  command because it preserves or safely selects the development database.
- `compose.yaml` is the immutable deployment definition. It requires explicit
  app, web and worker image references, binds the web proxy to loopback, and
  leaves migrations to the release process.

The current Compose definitions do not start Ollama. Embeddings remain disabled
by default and use a separately managed, private Ollama endpoint when enabled.

## Reference

- [Environment variables](configuration/ENVIRONMENT_VARIABLES.md)
- [Architecture](architecture/ARCHITECTURE.md)
- [Development setup](development/DEVELOPMENT_SETUP.md)
- [Upgrading](operations/UPGRADING.md)
- [Database lifecycle and persistence](operations/DATABASE_LIFECYCLE.md)
- [Backup and restore](operations/BACKUP_RESTORE.md)
- [Troubleshooting](operations/TROUBLESHOOTING.md)
- [Reference deployment](operations/REFERENCE_DEPLOYMENT.md)
- [Release validation matrix](operations/RELEASE_VALIDATION.md)

## Project

- [Contributing](CONTRIBUTING.md)
- [Security policy](SECURITY.md)
- [Changelog](CHANGELOG.md)
- [Roadmap](ROADMAP.md)
- [Apache License 2.0](../LICENSE)
- [Ownership and third-party notices](../THIRD_PARTY_NOTICES.md)

## Screenshots and video

Release screenshots will be added only after the public assets have completed
the same privacy and ownership review as the source snapshot. A technical
overview of governed lexical and vector retrieval is available on
[YouTube](https://youtu.be/-fEJ2lH_v4M). The video is a feature demonstration,
not an availability or production-readiness claim.
