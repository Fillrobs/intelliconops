# Support

IntelliconOps is a public preview. Support is best-effort and the release is
not backed by a production service-level agreement.

## Choose the right channel

- Use [GitHub Discussions](https://github.com/Fillrobs/intelliconops/discussions)
  for installation questions, usage questions, ideas and evaluation results.
- Use [GitHub Issues](https://github.com/Fillrobs/intelliconops/issues)
  for reproducible defects and clearly scoped documentation or contribution
  tasks.
- Use the private route in [SECURITY.md](SECURITY.md) for vulnerabilities.
  Never disclose exploitable findings in public.

## What to include

For an installation or defect report, include:

- the exact release or commit;
- operating system and CPU architecture;
- Docker Engine and Docker Compose versions;
- host resources and whether the test used WSL2;
- the failing command and expected versus actual result;
- `intelliconops:doctor` output with secrets removed; and
- relevant logs with credentials, tokens, hostnames and customer data redacted.

Before reporting, reproduce from a clean clone where practical and run:

```bash
docker compose -f compose.dev.yaml config -q
docker compose -f compose.dev.yaml exec app php artisan intelliconops:doctor
```

## Response expectations

During an announced evaluation campaign, the maintainer aims to acknowledge
new public reports within one working day. Acknowledgement does not imply that
a fix can be delivered immediately. Severity, reproducibility, release impact
and maintainer capacity determine prioritisation.

The project does not provide guaranteed emergency, incident-response, cloud
account or production-recovery support. Operators remain responsible for
backups, access control, infrastructure changes and recovery.
