# Roadmap

IntelliconOps is preparing an initial open-source public preview. This roadmap
records intended release outcomes, not promised dates. A row moves to complete
only when its evidence relates to the exact release candidate being published.

## v1.0.0-rc.1 — initial release candidate

| Work item | Current state | Required release evidence |
| --- | --- | --- |
| Final public documentation | In progress | Commands match `compose.dev.yaml` and `compose.yaml`; links, paths and newcomer instructions pass from a clean clone |
| Licence and attribution | Partial | Ownership and the known dependency/no-paid-licence review are recorded; final candidate SBOM notices and exact-image obligations still require regeneration |
| Disclosure review | Open | Public IP candidates, hostnames, samples, screenshots and generated/imported material classified and sanitised |
| Credential and build isolation | Partial | Historical-token disposition recorded; final build contexts and images contain no unresolved credentials |
| Worker and IaC hardening | Partial | Critical finding and Azure NSG issue remediated; rootless/capability-dropped runtime and bounded acceptance for remaining upstream/vendor highs recorded; exact candidate must be rescanned |
| Final security evidence | Open | Gitleaks, locked dependency audits, image/IaC scans and fresh CycloneDX SBOMs pass the named final commit |
| Portable release bundle | Partial | Deterministic Linux AMD64 bundle, safe environment template, checksums/notices and local first-run/restart/restore evidence exist; final version signing/provenance and independent host validation remain open |
| Independent installation | Open | Fresh Linux AMD64 host reaches a healthy system using only public instructions |
| Upgrade and recovery | Partial | Local first run, restart, restore and failed-target recovery passed; supported version upgrade, full state restore and uninstall remain open |
| Functional safety | Partial | 71 selected safety tests passed with 6 environment-gated skips; exact-bundle disposable Day 1/Day 2 run remains open |
| Public CI | Partial | GitHub-hosted, least-privilege checks on `main` and contributor PRs cover app, worker, frontend, Compose, secrets and dependency regressions without private CD |
| Release integrity | Open | Final images have registry digests, checksums, signatures/attestations, build provenance and tested verification instructions |
| Community entry point | Partial | README, DCO, code of conduct, security/support policy, roadmap, issue/PR templates and starter issues are ready |
| Clean repository migration | Open | New private clean-root upstream, protected `main`, Dependabot and private vulnerability reporting configured; legacy repository remains restricted |
| Publication | Deferred | Owner approves the exact commit, artifacts and public file set; anonymous clone, pull, verification and installation pass after publication |

## v1.0.x — release-candidate hardening and stable-release preparation

| Work item | Intended outcome |
| --- | --- |
| Dependency and image maintenance | Scheduled rescans, bounded exceptions and prompt patch releases for supported components |
| Installation feedback | Fix reproducible clean-host failures and turn verified limitations into tests and documentation |
| Upgrade compatibility | Qualify supported upgrade paths between public-preview releases and preserve tested rollback guidance |
| Runtime least privilege | Reduce worker, PHP and web privileges where compatible with WireGuard and automation requirements |
| Observability and operations | Improve health diagnostics, backup alerts, capacity guidance and operator-safe troubleshooting |
| Security response | Exercise private reporting, advisory, patch and disclosure processes against a supported release |

## v1.1.0 — portability and deployment improvements

| Work item | Intended outcome |
| --- | --- |
| ARM64 qualification | Build, scan and test ARM64 before adding it to the supported architecture matrix |
| Bootstrap improvements | Installation-specific administrator and secret bootstrap with no shared defaults |
| Optional local embeddings | Reviewed Compose override or profile for Ollama with pinned model, persistence, health and resource guidance |
| Deployment profiles | Additional deployment examples only after their network, secret, upgrade and recovery behavior is tested |
| Supply-chain automation | Repeatable SBOM, signing, attestation and consumer verification in the release workflow |

## v1.2.0 — community content and integrations

| Work item | Intended outcome |
| --- | --- |
| Curated knowledge and Blueprint packs | Synthetic, attributed, versioned examples with validation, checksums and safe import/remove procedures |
| Contribution walkthrough | End-to-end example from proposed community content through review, import and local approval |
| AI gateway integrations | Documented provider adapters behind the existing validated workflow-authoring contract |
| Provider coverage | Expand tested cloud and day-2 workflows according to contributor demand and maintainable support capacity |
| Community governance | Refine triage, maintainer responsibilities and release decisions using actual project participation |

## Later discovery — modular execution runners

Provider-specific AWS, Azure, Google Cloud and Ansible runners remain a future
architecture discovery item. They are not required for the initial public
preview. Revisit them only when measured isolation or maintenance benefits,
real usage and available engineering capacity justify the additional services.
