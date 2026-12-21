# IntelliconOps

IntelliconOps is a self-hosted infrastructure automation and platform
engineering control plane. The `v1.0.0-rc.1` release candidate is available as a
public preview; it is not a generally supported production release.

## Repository layout

| Path                   | Purpose                                                   |
| ---------------------- | --------------------------------------------------------- |
| `app/`                 | Laravel control plane, UI, queues and application tests   |
| `worker/`              | FastAPI execution worker and Python tests                 |
| `automation/ansible/`  | Reviewed Ansible configuration and playbooks              |
| `automation/opentofu/` | Versioned OpenTofu modules                                |
| `deploy/docker/`       | Canonical development and release image definitions       |
| `scripts/`             | Repository validation and developer utilities             |
| `IntelliconOpsDOCS/`   | Curated installation, configuration and operations guides |

There is one source tree for each runtime component. Versioned paths such as
`/v1/iac/plan` are HTTP API contracts, not filesystem directories.

## Local development

Copy `.env.example` to `.env`, replace every placeholder credential, then run:

```bash
python3 scripts/dev_up.py --build
```

The launcher creates, migrates and seeds a database on first use. Later starts
reuse the stable database volume without rebuilding. Use `--database-volume`
to adopt a specifically named existing volume.

The development stack uses the mock provider unless separately configured.
Do not use its demo accounts or development defaults in production.

The root `compose.yaml` is the immutable release-stack definition. It requires
explicit image references and installation-specific secrets; it is not the
source-build development entry point.

See the [public documentation](IntelliconOpsDOCS/README.md) for installation,
requirements, architecture, backup/restore and troubleshooting guidance.

## Licence

IntelliconAI UK Ltd owns the original, commissioned and AI-assisted project
material and licenses it under Apache-2.0; see [LICENSE](LICENSE),
[NOTICE](NOTICE) and [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md). The
checked-in project requires open-source components rather than a known paid
proprietary software licence; external cloud, hosting and managed-service costs
are separate. Public-preview publication is governed by the recorded security,
dependency, IP and distribution release gates.
