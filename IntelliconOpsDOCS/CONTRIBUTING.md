# Contributing to IntelliconOps

Thank you for helping improve IntelliconOps. The project welcomes focused bug
reports, documentation corrections, tests and narrowly scoped pull requests.

## Before opening a change

- Search existing issues and pull requests.
- Use a security report, not a public issue, for a suspected vulnerability.
- Discuss large features or architecture changes before investing in an
  implementation.
- Keep changes focused; unrelated refactors make infrastructure-safety review
  harder.

## Development process

1. Fork the repository and create a branch from `main`.
2. Follow the [development setup](development/DEVELOPMENT_SETUP.md).
3. Add tests for changed behavior and documentation for operator-visible
   changes.
4. Run the application tests/style checks, worker tests and front-end build
   relevant to the change.
5. Open a pull request explaining behavior, risk, verification and any
   migration or rollback considerations.

CI on `main` and contributor pull requests migrates and seeds a fresh
PostgreSQL database, then exercises the database-volume selector. Database
changes must therefore work both for a new installation and for an existing
installation upgraded in place.

Infrastructure actions must retain server-side authorization, group scope,
approval separation, audit recording and safe retries. AI-proposed content must
remain validated and must not become an authorization mechanism.

## Commit sign-off

Contributions use the Developer Certificate of Origin process. Sign off each
commit to certify that you have the right to submit it under the project
license:

```bash
git commit -s -m "type: concise description"
```

Do not submit employer-owned or third-party material without permission and
compatible licensing. Identify generated or adapted content in the pull
request.

## Pull-request checklist

- No secrets, private keys, tokens, real infrastructure identifiers, state or
  personal/customer data are included.
- Tests cover success, failure, authorization and tenant/group boundaries.
- Database changes are forward-compatible and have an upgrade/rollback plan.
- New dependencies are necessary, pinned appropriately and licence-reviewed.
- User-visible or operational changes update the documentation and changelog.
- Screenshots and fixtures use synthetic data and approved assets.

By submitting a contribution, you agree that it is licensed under the
[Apache License 2.0](../LICENSE), consistent with the repository’s contribution
terms.
