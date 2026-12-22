# IntelliconOps

> **Public preview:** `v1.0.0-rc.1` is a Linux AMD64 release candidate, not a
> generally supported production release.

IntelliconOps is an open-source, self-hosted platform for AI-assisted
infrastructure automation in which engineers review, approve and audit changes
before they run across AWS, Azure and Google Cloud.

AI can propose automation using approved engineering knowledge. Engineers keep
authority through versioning, validation, scoped permissions and approval.
OpenTofu, Python and Ansible perform the infrastructure work while
IntelliconOps preserves the workflow and evidence.

## Why evaluate it?

Use the preview if you are a platform or DevOps engineer who wants to inspect
the boundary between AI-assisted drafting, infrastructure-as-code planning,
human approval and controlled execution.

Start with the **mock provider**. The safe first run needs no cloud credentials
or AI key and cannot create real cloud resources.

```text
Request → Draft → Review → Validate → Approve → Execute → Verify
```

![IntelliconOps governed job history and verification output](https://intelliconops.com/images/job_7_log.webp)

## Run the safe evaluation

**Expected time:** 15–30 minutes once the prerequisites are installed.

**Host:** Linux AMD64 or Windows 11 with WSL2 and Ubuntu.

**Requirements:** Git, Python 3.10+, Docker and Docker Compose v2; recommended
resources are 4 CPU cores, 8 GiB RAM and 20 GiB free disk.

1. Follow the
   [tagged `v1.0.0-rc.1` Quick Start](https://github.com/Fillrobs/intelliconops/blob/v1.0.0-rc.1/IntelliconOpsDOCS/installation/QUICK_START.md).
2. Confirm the services are healthy with `intelliconops:doctor`.
3. Sign in to the local application and complete the documented mock-provider
   workflow.
4. Share the result through the
   [evaluation Discussion](https://github.com/Fillrobs/intelliconops/discussions)
   or [open an installation issue](https://github.com/Fillrobs/intelliconops/issues/new/choose).

The [Requirements](IntelliconOpsDOCS/installation/REQUIREMENTS.md) document
defines the exact supported and unqualified host boundary. Native Windows
containers and Linux ARM64 are not qualified.

## Public-preview boundary

Included for evaluation:

- a local simulated provider;
- AWS, Azure and Google Cloud adapters with differing workflow maturity;
- governed Blueprint and OpenTofu workflows;
- optional private Ollama embedding retrieval; and
- scoped permissions, approvals, audit history and operational evidence.

Not claimed:

- production readiness or equal provider parity;
- guarantee that AI output is always correct or safe;
- elimination of operator responsibility for review and validation; or
- a supported ARM64 release.

Review the
[release notes](IntelliconOpsDOCS/CHANGELOG.md),
[release validation matrix](IntelliconOpsDOCS/operations/RELEASE_VALIDATION.md)
and [production preparation](IntelliconOpsDOCS/installation/PRODUCTION.md)
before connecting credentials or exposing an endpoint.

## Help and participation

- Questions and installation help: [GitHub Discussions](https://github.com/Fillrobs/intelliconops/discussions)
- Reproducible defects and scoped work:
  [GitHub Issues](https://github.com/Fillrobs/intelliconops/issues)
- Support scope and response expectations: [SUPPORT.md](SUPPORT.md)
- Contribution workflow: [CONTRIBUTING.md](CONTRIBUTING.md)
- Private security reports: [SECURITY.md](SECURITY.md)

Do not post credentials, `.env` files, tokens, cloud identifiers, customer
data or private hostnames. Security reports must use the private route.

## Documentation

Start with the
[documentation index](IntelliconOpsDOCS/README.md):

- [Quick Start](IntelliconOpsDOCS/installation/QUICK_START.md)
- [Requirements](IntelliconOpsDOCS/installation/REQUIREMENTS.md)
- [Architecture](IntelliconOpsDOCS/architecture/ARCHITECTURE.md)
- [Troubleshooting](IntelliconOpsDOCS/operations/TROUBLESHOOTING.md)
- [Backup and restore](IntelliconOpsDOCS/operations/BACKUP_RESTORE.md)
- [Self-hosted installation](IntelliconOpsDOCS/installation/SELF_HOSTED.md)

## Repository layout

| Path | Purpose |
| --- | --- |
| `app/` | Laravel control plane, UI, queues and application tests |
| `worker/` | FastAPI execution worker and Python tests |
| `automation/ansible/` | Reviewed Ansible configuration and playbooks |
| `automation/opentofu/` | Versioned OpenTofu modules |
| `deploy/docker/` | Development and release image definitions |
| `scripts/` | Repository validation and developer utilities |
| `IntelliconOpsDOCS/` | Installation, configuration and operations guides |

## Local development

After reading the contributor guidance, copy `.env.example` to `.env`, replace
every placeholder credential and run:

```bash
python3 scripts/dev_up.py --build
```

The launcher creates, migrates and seeds a database on first use. Later starts
reuse the stable database volume. The mock provider is used unless a real
provider is explicitly configured. Never use demo accounts or development
defaults in production.

## Licence

IntelliconAI UK Ltd owns the original, commissioned and AI-assisted project
material and licenses it under Apache-2.0; see [LICENSE](LICENSE),
[NOTICE](NOTICE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md).
External cloud, hosting and managed-service costs remain the operator's
responsibility.
