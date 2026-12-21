# Security policy

## Reporting a vulnerability

Please report suspected vulnerabilities privately through GitHub's
**Security** tab using **Report a vulnerability**. Include:

- the affected version, commit or image digest;
- the component and configuration involved;
- reproduction steps or a minimal proof of concept;
- likely impact and required privileges; and
- any suggested mitigation.

Do not open a public issue, publish exploit details or test against systems you
do not own or have explicit permission to assess. Do not include live secrets
or personal/customer data in the report.

If private vulnerability reporting is unavailable, open a public issue that
only asks maintainers to enable a private contact route; do not disclose the
vulnerability in that issue.

## Response

Maintainers will acknowledge a complete report as capacity allows, validate
scope, coordinate a fix and agree on disclosure timing. This project does not
currently promise a contractual response or remediation SLA.

## Supported versions

IntelliconOps has not yet published its first supported public preview. The
private release candidate and development branches must not be treated as a
supported production release. Once releases begin, this section will list the
supported series; normally only the latest public-preview release will receive
security fixes.

## Security boundaries

IntelliconOps can hold cloud identities and can direct infrastructure changes.
Deployers are responsible for TLS, host/container hardening, least-privilege
provider roles, secret storage, network isolation, backup recovery and timely
dependency/image updates. The Python worker is a privileged internal service
and must never be exposed directly to the internet.

See [production preparation](installation/PRODUCTION.md) for the baseline
deployment checklist.
