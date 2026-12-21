# Architecture

IntelliconOps separates user-facing policy and durable records from privileged
provider execution.

```mermaid
flowchart LR
    U[Browser or API client] -->|HTTPS| N[Reverse proxy / nginx]
    N --> A[Laravel application]
    A --> P[(PostgreSQL + pgvector)]
    A --> R[(Redis)]
    Q[Laravel queue worker] --> R
    Q --> P
    Q -->|Authenticated internal HTTP| W[FastAPI automation worker]
    S[Laravel scheduler] --> P
    S --> R
    W --> C[Cloud APIs]
    W --> T[OpenTofu / Ansible / WireGuard]
    A -->|Optional, classified content only| O[Ollama embeddings]
```

## Components

**Web application.** Laravel owns authentication, RBAC, group scope, approval
state, Blueprints, knowledge governance, audit records and the user interface.
It does not grant authority merely because a worker or model returns a value.

**Queue and scheduler.** Redis-backed queue processes execute longer-running
operations. The scheduler launches discovery, drift, orphan detection, backup,
lease, cost and maintenance jobs. Durable business state remains in
PostgreSQL.

**Automation worker.** FastAPI exposes an authenticated internal API and wraps
provider SDKs, OpenTofu, Ansible, cloud CLIs, SSH and managed connectivity. It
is a privileged execution boundary and must not be internet-accessible.

**PostgreSQL.** Stores users, roles, scope, provider records, approvals, jobs,
audit history, knowledge and optional pgvector embeddings.

**Redis.** Provides queues and cache. It is operationally important but is not
the system of record for completed infrastructure decisions.

**Ollama.** Optional inference for embeddings. The checked-in Compose files do
not start it; an operator must provide a separately managed endpoint over a
private path. Classification and rollout policy is enforced before eligible
content is sent.

## Operation flow

1. A user submits an action in an authorised group.
2. Laravel validates role, scope, input and any approval requirement.
3. The application writes durable job and audit state.
4. A queue worker dispatches an authenticated request to the automation worker.
5. The worker validates the request and calls the selected provider/tool.
6. Results return to Laravel and are recorded before presentation to the user.

For OpenTofu, plan and apply are separate decisions. Approval applies to a
specific, time-limited plan; a changed or expired plan must be reviewed again.

## Trust boundaries

- Browser input is untrusted and is authorised server-side.
- App-to-worker traffic uses a shared token on a private network.
- Provider credentials grant external impact and require least privilege.
- SSH, WireGuard and IaC state are sensitive persistent material.
- Model output is untrusted structured input, never an authorization source.
- Webhooks and API tokens are external interfaces and should be scoped,
  rotated and audited.

## Availability and scaling

The initial Compose topology is single-host. It does not provide automatic
database failover, distributed locking guarantees across independently managed
sites or zero-downtime migrations. Scale queue consumers only after confirming
provider rate limits and job idempotency. A multi-host production architecture
requires an external PostgreSQL/Redis design, shared private storage and tested
worker routing.
