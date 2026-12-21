# Changelog

All notable changes to IntelliconOps will be documented here. The project aims
to follow [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and Semantic
Versioning once public releases begin.

## [Unreleased]

### Added

No unreleased changes are recorded yet.

## [v1.0.0-rc.1] - 2026-12-21

Initial public preview release candidate.

### Added

- Initial open-source documentation surface covering installation,
  configuration, architecture, development, operations and community policy.
- Roadmap for public-preview release gates and later hardening, portability and
  community milestones.
- Documentation aligned with the flattened `compose.dev.yaml`/`compose.yaml`
  split and current worker privilege/runtime configuration.
- IntelliconAI UK Ltd ownership, AI-assisted development provenance and
  third-party licensing notices, including the no-known-paid-software-licence
  declaration and external service-cost caveat.
- Apache-2.0 contribution terms and Developer Certificate of Origin sign-off.
- Worker hardening with rootless defaults, capability-dropped Compose services
  and an explicit, privileged WireGuard overlay.
- Stable PostgreSQL volume identity across development restarts and extracted
  release directories, with safe existing-volume selection, first-run seeding
  and CI coverage for fresh database bootstrap.

### Security

- Public-preview publication remains gated on the recorded licence, dependency,
  image, provenance, clean-install and recovery reviews.

## Releases

`v1.0.0-rc.1` is a public preview, not a generally supported production
release. Its GitHub Release contains the source tag, Linux AMD64 bundle,
checksums, exact image digests, SPDX SBOMs, vulnerability evidence and build
provenance.
