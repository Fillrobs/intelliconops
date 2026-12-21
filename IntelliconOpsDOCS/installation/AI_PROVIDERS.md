# AI providers

AI features are optional. Infrastructure execution, approvals and output
validation remain local application responsibilities; a model response is
never trusted as authorization.

## Ollama embeddings

The governed knowledge-retrieval path supports an owner-controlled Ollama
endpoint. The registered production candidate is `nomic-embed-text:v1.5` with
a pinned model revision, 768 dimensions and cosine distance. Changing the
model, revision, preprocessing or dimensions requires a new embedding
generation and re-indexing.

Relevant settings include:

```dotenv
KNOWLEDGE_EMBEDDING_ENABLED=false
KNOWLEDGE_HYBRID_ENABLED=false
KNOWLEDGE_EMBEDDING_ROLLOUT_SCOPES=
KNOWLEDGE_EMBEDDING_GENERATION=nomic-embed-text-v1.5-0a109f42
KNOWLEDGE_OLLAMA_BASE_URL=http://ollama.internal:11434
```

The current `compose.dev.yaml` and `compose.yaml` do not define an Ollama
service. `ollama.internal` above is illustrative: replace it with a private
endpoint that is resolvable and reachable from the application containers. If
an operator adds an `ollama-embeddings` service to a private override, the
application default `http://ollama-embeddings:11434` can be used on that
private Compose network.

Keep both feature flags false until the model is available, the destination is
approved for the source data and a rollout scope has been selected. Permitted
knowledge classifications are `public` and `approved_internal`; unknown,
draft, confidential, restricted and unapproved material is denied by default.

For remote Ollama, use a private authenticated network path. Do not send
internal knowledge to a publicly exposed Ollama endpoint.

## Connect an AI provider

You can run IntelliconOps without AI. AI only helps draft a workflow. It does
not approve or run infrastructure changes.

The direct setup currently supported is DeepSeek:

```dotenv
DEEPSEEK_API=<your-api-key>
DEEPSEEK_API_URL=https://api.deepseek.com
DEEPSEEK_MODEL=<your-model-name>
```

For another provider, such as OpenAI, Anthropic, Azure OpenAI or Bedrock, you
need a separate service between that provider and IntelliconOps:

```dotenv
WORKFLOW_AUTHORING_URL=https://your-ai-service.example/workflows
WORKFLOW_AUTHORING_TOKEN=<secret>
WORKFLOW_AUTHORING_MODEL=<your-model-name>
```

That service must return a draft in the format IntelliconOps expects.
IntelliconOps then checks the draft before it can be used. This is a custom
integration, not a built-in OpenAI, Anthropic, Azure OpenAI or Bedrock
connection.

Add only one setup to the root `.env` file. Do not set both the direct DeepSeek
settings and the separate-service settings. The website has no screen for API
keys. Never put a key in a Blueprint, screenshot, issue, commit or command
history.

After editing `.env`, apply the change:

```bash
docker compose -f compose.dev.yaml config -q
docker compose -f compose.dev.yaml up -d --force-recreate app queue
docker compose -f compose.dev.yaml logs --tail=100 app queue
```

## Costs and responsibility

IntelliconOps does not include cloud or model subscriptions. You supply and own the provider accounts and keys:

| Capability | Credential/identity supplied by operator | Potential cost |
| --- | --- | --- |
| Azure automation | Service-principal or workload identity with least privilege | VM, disk, network, storage and API use |
| AWS automation | Roles Anywhere identity and role permissions | EC2, networking, NAT, storage and request usage |
| GCP automation | Service-account JSON scoped to the selected project | Compute Engine, networking, storage and request usage |
| SSH/Ansible | Installation-specific private key and approved host scope | The managed host/provider, not IntelliconOps |
| AI drafting | API key or token for the selected AI service | Model requests and data processing |
| Ollama embeddings | Network path or authentication to an operator-managed Ollama host | Hardware, power, hosting and model storage; no per-token fee unless the operator adds a service |

Credential values are not sent to the model. Blueprints and workflow execution
resolve provider credentials locally in the application/worker boundary.
Operators must review provider retention, regionality, budgets, quotas and
service terms before enabling a credential.

## Privacy and provider choice

Before enabling AI, check where the provider sends and stores submitted data,
what it costs, and which retention or regional rules apply. Do not send secrets
or cloud credentials to the AI service.

## Disabled and missing-provider behaviour

- With embedding flags disabled, the knowledge path remains lexical and does
  not call Ollama.
- If an enabled Ollama endpoint is unavailable, retrieval falls back to lexical
  search and records the failure rather than blocking all knowledge access.
- Missing cloud credentials fail validation before an infrastructure action;
  no unsigned or placeholder credential is substituted.
- If the AI service is missing or fails, existing Blueprints still work but AI
  drafting is unavailable.
- Model output is validated as data and never bypasses approval, scope or
  credential policy.
