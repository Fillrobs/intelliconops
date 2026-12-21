<div class="modal fade" id="blueprintAuthoringHelp" tabindex="-1" aria-labelledby="blueprintAuthoringHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div><div class="eyebrow">BLUEPRINT AUTHORING</div><h2 class="modal-title h4" id="blueprintAuthoringHelpTitle">How prompts, the LLM API, and knowledge work</h2></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-primary">
                    <strong>No copy and paste from ChatGPT is required.</strong> Enter the request on <em>Create blueprint</em>; the browser calls IntelliconOps, IntelliconOps retrieves approved context, and the server calls the configured LLM gateway API.
                </div>

                <h3 class="h5">The normal authoring flow</h3>
                <ol class="mb-4">
                    <li class="mb-2"><strong>Prepare knowledge:</strong> add your approved build conventions, package sources, security rules, and Ansible patterns on the Automation knowledge page.</li>
                    <li class="mb-2"><strong>Review and approve it:</strong> new sources cannot reach the model until an administrator explicitly approves them.</li>
                    <li class="mb-2"><strong>Describe the service:</strong> select the provider and OS, enter a plain-language prompt, and choose <em>Generate blueprint draft</em>.</li>
                    <li class="mb-2"><strong>Review the populated fields:</strong> the API response fills the catalogue details, request JSON Schema, defaults, workflow JSON, embedded Ansible, and day-2 actions.</li>
                    <li><strong>Create, validate, and publish:</strong> save the draft, run workflow validation and Ansible syntax checks on its detail page, review the result, and only then publish it.</li>
                </ol>

                <h3 class="h5 mt-4">Supported cloud providers</h3>
                <p class="small mb-2">Blueprints target the providers configured in your platform. The dropdown on this page shows all available options:</p>
                <ul class="small mb-0">
                    @foreach(config('cloud-providers.providers', []) as $key => $p)
                    <li><strong>{{ $p['label'] ?? $key }}</strong> — {{ $key === 'azure' ? 'Azure Resource Manager provisioning via service principal.' : ($key === 'aws' ? 'EC2 provisioning via IAM Roles Anywhere with your provisioned VPC.' : ($key === 'gcp' ? 'Compute Engine provisioning via service account.' : 'Local simulator for offline testing.')) }}</li>
                    @endforeach
                </ul>

                <div class="row g-4">
                    <div class="col-lg-6">
                        <h3 class="h5">What Automation knowledge does</h3>
                        <p class="small">It is a governed reference library, not model training. For each prompt, IntelliconOps selects a small number of approved sources matching the provider, OS, and prompt terms and sends those extracts with the API request.</p>
                        <ul class="small mb-0">
                            <li>Use it for organisation standards and known-good examples.</li>
                            <li>Set provider and OS scope as narrowly as practical.</li>
                            <li>Never store passwords, tokens, private keys, or customer data.</li>
                            <li>Remove approval immediately if guidance becomes obsolete.</li>
                        </ul>
                    </div>
                    <div class="col-lg-6">
                        <h3 class="h5">Connect DeepSeek directly</h3>
                        <p class="small mb-2">Set these values in the root <code>.env</code> file, then recreate the app container:</p>
                        <pre class="bg-dark text-light rounded p-3 small"><code>DEEPSEEK_API=your-server-side-api-key
DEEPSEEK_API_URL=https://api.deepseek.com
DEEPSEEK_MODEL=your-approved-deepseek-model</code></pre>
                        <p class="small">IntelliconOps calls DeepSeek's <code>/chat/completions</code> API itself and requests JSON output. The API key remains server-side.</p>
                        <details>
                            <summary class="small text-primary">Alternative: use an organisation LLM gateway</summary>
                            <p class="small mt-2 mb-2">If DeepSeek is not configured, these settings connect an IntelliconOps-compatible gateway:</p>
                        <pre class="bg-dark text-light rounded p-3 small"><code>WORKFLOW_AUTHORING_URL=https://your-gateway.example/blueprints
WORKFLOW_AUTHORING_TOKEN=your-server-side-token
WORKFLOW_AUTHORING_MODEL=your-approved-model</code></pre>
                            <p class="small mb-0">The gateway must accept the structured authoring request and return a <code>blueprint_draft</code> object. Do not use <code>chat.openai.com</code> as this URL.</p>
                        </details>
                    </div>
                </div>

                <h3 class="h5 mt-4">What happens without an LLM connection?</h3>
                <p class="small mb-0">IntelliconOps clearly shows <strong>Safe local mode</strong>. It can create the built-in Linux Nginx or Apache starter, but it cannot interpret arbitrary requests, draft Windows automation, or consume the knowledge library. Manual JSON editing remains available for experienced administrators.</p>

                <h3 class="h5 mt-4">Using passwords and other secrets</h3>
                <p class="small mb-2">Never place a password value in a prompt, blueprint, variable, or playbook. First create a write-only entry in the <a href="{{ route('workflow-secrets.index') }}">Secrets Vault</a>, then use a named placeholder such as <code>{POSTGRES_ADMIN_PASSWORD}</code>. The generated workflow converts it to a vault reference:</p>
                <pre class="bg-dark text-light rounded p-3 small"><code>"secret_references": {
  "postgres_admin_password": "vault://POSTGRES_ADMIN_PASSWORD"
}</code></pre>
                <p class="small mb-0">The LLM receives only available reference names and never receives vault values. Do not reuse <code>SEED_PASSWORD</code>; it exists only for local demonstration accounts.</p>

                <div class="alert alert-warning small mt-4 mb-0"><strong>Generated does not mean trusted.</strong> Retrieved text and model output are treated as untrusted input. Local validation, secret checks, worker-side syntax checks, human review, and the normal publication gate still apply.</div>
            </div>
            <div class="modal-footer">
                @if(request()->routeIs('automation-knowledge.*'))<a href="{{ route('blueprints.create') }}" class="btn btn-outline-primary">Open Blueprint Studio</a>@endif
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Back to the page</button>
            </div>
        </div>
    </div>
</div>
