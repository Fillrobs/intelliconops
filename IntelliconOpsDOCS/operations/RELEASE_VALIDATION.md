# Release validation matrix

This matrix distinguishes implemented/disposable verification from independent
host and publication evidence. The existence of a passing local test does not
make a release generally supported.

| Area | Candidate evidence | Remaining qualification |
| --- | --- | --- |
| Deterministic bundle | Repeated Linux AMD64 packaging produces identical archive SHA-256; floating image tags are rejected | Sign and provenance-stage the final selected version |
| First run | Migrations, unique administrator bootstrap, HTTP login, no demo users and fresh-development bootstrap are covered | Repeat on an independent clean Ubuntu/Debian host |
| Persistence/restart | Stable Compose/volume identity and full restart preserved application and database state; ambiguous legacy selection fails closed | Independent host/service, upgrade-directory and reboot evidence |
| Backup/recovery | Encrypted backup created and verified; a post-backup user row was removed by restore | Restore all non-database state and verify application usability from an off-host copy |
| Upgrade | Exact local image replacement returned the service to healthy state | Rehearse supported version N to N+1 after release versions exist |
| Failed target | An invalid digest/tag pull failed before replacement and the known-good environment recovered | Exercise failure after migration and partial service replacement |
| Day 1/Day 2 safety | 77 selected tests exercised approval, revocation, scope, retry/timeout, cleanup and outage fallback | Disposable end-to-end cloud simulation against the exact release bundle |
| AI/provider absence | Lexical fallback and missing-provider validation have automated coverage | Independently verify operator-visible disabled/missing behaviour |
| External network | Loopback-only web publication and private service networks parse from Compose | Host firewall/reverse proxy/TLS smoke test on an independent host |

Environment-gated integration tests remain skipped until their isolated provider
or timeout fixture is configured. Record skip reasons; do not report them as a
passed external-integration check.
