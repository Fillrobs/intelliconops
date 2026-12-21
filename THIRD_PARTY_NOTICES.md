# Third-party notices

IntelliconOps is original project material owned by IntelliconAI UK Ltd and
licensed under Apache-2.0 as described in `LICENSE` and `NOTICE`.

IntelliconOps also downloads or invokes third-party software. Those components
remain subject to their own licences; Apache-2.0 applies to IntelliconOps, not
to the third-party software. The project has no known requirement to buy a
commercial software licence to build the source or run the local simulator.
Cloud providers, hosting, managed AI services, Docker Desktop subscriptions and
other external services may have separate service, usage or account terms.

## Source dependencies

The locked source dependencies declare the following licence families:

| Area | Evidence | Declared licences |
| --- | --- | --- |
| Application runtime and development | `app/composer.lock` | MIT, BSD-3-Clause and Apache-2.0; Nette packages are available under BSD-3-Clause as an alternative to their GPL options |
| Front-end build | `app/package-lock.json` | MIT, ISC, Apache-2.0, BSD-3-Clause, 0BSD and MPL-2.0 |
| Worker runtime | `worker/requirements.txt` and the worker SBOM | MIT, BSD-3-Clause and Apache-2.0 for the direct Python runtime packages |
| Automation | `automation/ansible/collections/requirements.yml` | Upstream Ansible collection licences retained by each collection |
| Infrastructure providers | `automation/opentofu/` provider locks | Upstream OpenTofu provider terms; provider binaries are downloaded at runtime |

The application and front-end locks do not contain paid proprietary package
entitlements. `node_modules` and Composer development packages are not treated
as IntelliconOps-authored material.

## Bundled command-line tools

The worker release image installs:

- Azure CLI;
- AWS CLI;
- Google Cloud CLI;
- AWS Roles Anywhere signing helper;
- OpenTofu;
- Ansible and the declared Ansible collections;
- OpenSSH, WireGuard and operating-system packages.

These are third-party tools with their upstream copyright and licence notices.
The release must include the applicable upstream notices and source-offer or
source-availability information required by licences such as GPL and MPL.
Unmodified tools are separate executables or packages; their licences do not
change the Apache-2.0 licence of IntelliconOps original source.

## Fonts and UI assets

The build downloads Instrument Sans through the configured Vite font provider.
Font redistribution terms must travel with any built font files. The checked-in
favicon artwork and IntelliconOps UI composition are project-created material
owned or commissioned by IntelliconAI UK Ltd. Upstream framework, icon and
browser assets retain their original licences.

## Release evidence

Every candidate image must be accompanied by:

- a CycloneDX SBOM;
- an image-digest and source-commit record;
- this notice file and the Apache-2.0 licence;
- applicable licence texts and source-availability information required by
  redistributed components; and
- a finding-specific review of any missing or conflicting licence metadata.

The SBOM is generated from the exact image and is the authoritative component
inventory for that candidate. A missing licence field does not establish that
the component has no licence or may be ignored.
