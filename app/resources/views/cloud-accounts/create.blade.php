@extends('layouts.app')
@section('title', $account ? 'Edit cloud account' : 'Add cloud account')
@section('content')
<div class="row justify-content-center">
    <div class="col-xl-8">
        <div class="d-flex justify-content-between align-items-start gap-3 mb-4">
            <div>
                <div class="eyebrow">PROVIDER CONNECTION</div>
                <h1 class="page-title">{{ $account ? 'Edit cloud account' : 'Add cloud account' }}</h1>
                <p class="text-secondary mb-0">Register a least-privilege provider identity and the cloud boundary IntelliconOps will manage.</p>
            </div>
            <button type="button" class="btn btn-outline-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#cloudAccountHelp">
                <i class="bi bi-question-circle me-1"></i> Help
            </button>
        </div>

        <form method="post" action="{{ $account ? route('cloud-accounts.update', $account) : route('cloud-accounts.store') }}" novalidate>
            @csrf
            @if($account) @method('PUT') @endif
            @php($selectedProvider = old('provider', $account?->provider ?? 'azure'))
            <div class="card panel-card">
                <div class="card-body p-4">
                    <div class="mb-4">
                        <label class="form-label">Display name</label>
                        <input class="form-control" name="name" value="{{ old('name', $account?->name) }}" required>
                    </div>

                    <input type="hidden" name="provider" id="provider" value="{{ $selectedProvider }}" data-provider-selector>

                    {{-- Create mode: show provider tabs for selection --}}
                    @if(!$account)
                    <div class="mb-2"><span class="form-label d-block">Cloud provider</span><span class="form-text">Choose a provider tab and complete only that provider's connection values.</span></div>
                    <ul class="nav nav-pills nav-fill gap-2 mb-4" id="providerTabs" role="tablist" aria-label="Cloud provider">
                        <li class="nav-item" role="presentation"><button class="nav-link border w-100 {{ $selectedProvider === 'azure' ? 'active' : '' }}" id="azure-provider-tab" data-bs-toggle="pill" data-bs-target="#azureProvider" data-provider-tab="azure" type="button" role="tab" aria-controls="azureProvider" aria-selected="{{ $selectedProvider === 'azure' ? 'true' : 'false' }}"><i class="bi bi-cloud me-1"></i>Microsoft Azure</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link border w-100 {{ $selectedProvider === 'aws' ? 'active' : '' }}" id="aws-provider-tab" data-bs-toggle="pill" data-bs-target="#awsProvider" data-provider-tab="aws" type="button" role="tab" aria-controls="awsProvider" aria-selected="{{ $selectedProvider === 'aws' ? 'true' : 'false' }}"><i class="bi bi-clouds me-1"></i>Amazon Web Services</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link border w-100 {{ $selectedProvider === 'gcp' ? 'active' : '' }}" id="gcp-provider-tab" data-bs-toggle="pill" data-bs-target="#gcpProvider" data-provider-tab="gcp" type="button" role="tab" aria-controls="gcpProvider" aria-selected="{{ $selectedProvider === 'gcp' ? 'true' : 'false' }}"><i class="bi bi-google me-1"></i>Google Cloud</button></li>
                        <li class="nav-item" role="presentation"><button class="nav-link border w-100 {{ $selectedProvider === 'mock' ? 'active' : '' }}" id="mock-provider-tab" data-bs-toggle="pill" data-bs-target="#mockProvider" data-provider-tab="mock" type="button" role="tab" aria-controls="mockProvider" aria-selected="{{ $selectedProvider === 'mock' ? 'true' : 'false' }}"><i class="bi bi-laptop me-1"></i>Local simulator</button></li>
                    </ul>
                    @else
                    {{-- Edit mode: show current provider as a read-only label --}}
                    <div class="mb-4">
                        <span class="form-label d-block">Cloud provider</span>
                        <span class="badge bg-secondary fs-6">
                            @if($selectedProvider === 'azure')<i class="bi bi-cloud me-1"></i>Microsoft Azure
                            @elseif($selectedProvider === 'aws')<i class="bi bi-clouds me-1"></i>Amazon Web Services
                            @elseif($selectedProvider === 'gcp')<i class="bi bi-google me-1"></i>Google Cloud Platform
                            @else<i class="bi bi-laptop me-1"></i>Local simulator
                            @endif
                        </span>
                        <span class="form-text d-block mt-1">The cloud provider cannot be changed after the account is created.</span>
                    </div>
                    @endif

                    <div class="tab-content" id="providerTabContent">
                        <div class="tab-pane fade {{ $selectedProvider === 'azure' ? 'show active' : '' }}" id="azureProvider" data-provider-field="azure" role="tabpanel" aria-labelledby="azure-provider-tab">
                            <div class="row g-3">
                                <div class="col-md-6"><label class="form-label">Tenant ID</label><input class="form-control font-monospace" name="tenant_id" value="{{ old('tenant_id', $account?->tenant_id) }}" data-provider-required></div>
                                <div class="col-md-6"><label class="form-label">Subscription ID</label><input class="form-control font-monospace" name="subscription_id" value="{{ old('subscription_id', $account?->subscription_id) }}" data-provider-required></div>
                                <div class="col-md-6"><label class="form-label">Client ID</label><input class="form-control font-monospace" name="client_id" value="{{ old('client_id', $account?->client_id) }}" data-provider-required></div>
                                <div class="col-md-6"><label class="form-label">Client secret</label><input type="password" autocomplete="new-password" class="form-control" name="client_secret"><div class="form-text">{{ $account ? 'Leave blank to keep the currently saved secret.' : "Encrypted using Laravel's application key." }}</div></div>
                                <div class="col-12"><label class="form-label">Default VNet resource group <span class="text-secondary">(optional)</span></label><input class="form-control" name="default_vnet_resource_group" value="{{ old('default_vnet_resource_group', $account?->settings['default_vnet_resource_group'] ?? null) }}"></div>
                            </div>
                        </div>

                        <div class="tab-pane fade {{ $selectedProvider === 'aws' ? 'show active' : '' }}" id="awsProvider" data-provider-field="aws" role="tabpanel" aria-labelledby="aws-provider-tab">
                            <div class="alert alert-warning"><strong>AWS onboarding uses IAM Roles Anywhere.</strong> Deploy the reviewed CloudFormation bootstrap first, then copy its outputs below. The account remains disabled until the AWS worker adapter and published AWS blueprints are available.</div>
                            <div class="row g-3">
                                <div class="col-md-6"><label class="form-label" for="aws_account_id">AWS account ID</label><input class="form-control font-monospace" id="aws_account_id" name="aws_account_id" inputmode="numeric" pattern="[0-9]{12}" maxlength="12" value="{{ old('aws_account_id', $account?->settings['aws_account_id'] ?? null) }}" placeholder="123456789012" data-provider-required><div class="form-text">The 12-digit account containing the resources to manage.</div></div>
                                <div class="col-md-6"><label class="form-label">Default AWS region</label><input class="form-control font-monospace" name="aws_default_region" value="{{ old('aws_default_region', $account?->settings['aws_default_region'] ?? 'eu-west-2') }}" placeholder="eu-west-2" data-provider-required></div>
                                <div class="col-12"><label class="form-label" for="aws_workload_security_group_id">Workload security group ID <span class="text-secondary">(required for generated OpenTofu Blueprints)</span></label><input class="form-control font-monospace" id="aws_workload_security_group_id" name="aws_workload_security_group_id" value="{{ old('aws_workload_security_group_id', $account?->settings['aws_workload_security_group_id'] ?? null) }}" placeholder="sg-0123456789abcdef0"><div class="form-text text-warning"><strong>Use a dedicated workload security group.</strong> Do not enter the WireGuard tunnel/router security group; generated workloads bind only to this separate connection setting.</div></div>
                                <div class="col-12">
                                    <label class="form-label" for="aws_role_arn">
                                        IAM Roles Anywhere role ARN
                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-bs-toggle="tooltip" data-bs-title="In the AWS Console, go to IAM > Roles, click the role created by the CloudFormation bootstrap (e.g. intelliconops-worker), and copy the ARN shown at the top of the summary. You can also copy RoleArn from the CloudFormation stack Outputs tab. Do not use an STS assumed-role ARN (sts:AssumeRole)." aria-label="Help for the IAM Roles Anywhere role ARN">
                                            <i class="bi bi-question-circle"></i>
                                        </button>
                                    </label>
                                    <input class="form-control font-monospace" id="aws_role_arn" name="aws_role_arn" value="{{ old('aws_role_arn', $account?->settings['aws_role_arn'] ?? null) }}" placeholder="arn:aws:iam::123456789012:role/intelliconops-worker" autocomplete="off" spellcheck="false" data-provider-required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="aws_trust_anchor_arn">
                                        Roles Anywhere trust-anchor ARN
                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-bs-toggle="tooltip" data-bs-title="Copy TrustAnchorArn from the CloudFormation stack Outputs tab. It identifies the public CA AWS trusts for this Docker worker." aria-label="Help for the Roles Anywhere trust anchor ARN">
                                            <i class="bi bi-question-circle"></i>
                                        </button>
                                    </label>
                                    <input class="form-control font-monospace" id="aws_trust_anchor_arn" name="aws_trust_anchor_arn" value="{{ old('aws_trust_anchor_arn', $account?->settings['aws_trust_anchor_arn'] ?? null) }}" placeholder="arn:aws:rolesanywhere:eu-west-2:123456789012:trust-anchor/…" autocomplete="off" spellcheck="false" data-provider-required>
                                </div>
                                <div class="col-12">
                                    <label class="form-label" for="aws_profile_arn">
                                        Roles Anywhere profile ARN
                                        <button type="button" class="btn btn-link btn-sm p-0 ms-1 align-baseline" data-bs-toggle="tooltip" data-bs-title="Copy ProfileArn from the same CloudFormation stack Outputs tab. The profile limits which IAM role the certificate may request." aria-label="Help for the Roles Anywhere profile ARN">
                                            <i class="bi bi-question-circle"></i>
                                        </button>
                                    </label>
                                    <input class="form-control font-monospace" id="aws_profile_arn" name="aws_profile_arn" value="{{ old('aws_profile_arn', $account?->settings['aws_profile_arn'] ?? null) }}" placeholder="arn:aws:rolesanywhere:eu-west-2:123456789012:profile/…" autocomplete="off" spellcheck="false" data-provider-required>
                                </div>
                            </div>
                        </div>

                        <div class="tab-pane fade {{ $selectedProvider === 'mock' ? 'show active' : '' }}" id="mockProvider" data-provider-field="mock" role="tabpanel" aria-labelledby="mock-provider-tab">
                            <div class="alert alert-info mb-0">The local simulator needs no provider IDs or credentials and creates no billable cloud resources.</div>
                        </div>

                        <div class="tab-pane fade {{ $selectedProvider === 'gcp' ? 'show active' : '' }}" id="gcpProvider" data-provider-field="gcp" role="tabpanel" aria-labelledby="gcp-provider-tab">
                            <div class="alert alert-info"><strong>Google Cloud uses a service account JSON key for authentication.</strong> Create a dedicated service account with Compute Engine permissions, generate a JSON key, and paste its contents below.</div>
                            <div class="row g-3">
                                <div class="col-md-6"><label class="form-label" for="gcp_project_id">Project ID</label><input class="form-control font-monospace" id="gcp_project_id" name="gcp_project_id" autocomplete="off" value="{{ old('gcp_project_id', $account?->settings['gcp_project_id'] ?? null) }}" placeholder="my-gcp-project" data-provider-required><div class="form-text">The GCP project ID (not the project name or number).</div></div>
                                <div class="col-md-6"><label class="form-label" for="gcp_default_region">Default region</label><input class="form-control font-monospace" id="gcp_default_region" name="gcp_default_region" autocomplete="off" value="{{ old('gcp_default_region', $account?->settings['gcp_default_region'] ?? 'europe-west2') }}" placeholder="europe-west2" data-provider-required></div>
                                <div class="col-12"><label class="form-label" for="gcp_service_account_email">Service account email</label><input class="form-control font-monospace" id="gcp_service_account_email" name="gcp_service_account_email" type="email" autocomplete="email" value="{{ old('gcp_service_account_email', $account?->settings['gcp_service_account_email'] ?? null) }}" placeholder="intelliconops@my-gcp-project.iam.gserviceaccount.com" data-provider-required></div>
                                <div class="col-12"><label class="form-label" for="gcp_disk_encryption_key">Customer-managed disk KMS key</label><input class="form-control font-monospace" id="gcp_disk_encryption_key" name="gcp_disk_encryption_key" autocomplete="off" value="{{ old('gcp_disk_encryption_key', $account?->settings['gcp_disk_encryption_key'] ?? null) }}" placeholder="projects/my-gcp-project/locations/europe-west2/keyRings/intelliconops/cryptoKeys/boot-disk" data-provider-required><div class="form-text">Required Cloud KMS crypto-key resource name for Compute Engine boot disks.</div></div>
                                <div class="col-12">
                                    <label class="form-label" for="gcp_service_account_key">Service account JSON key</label>
                                    @if($account && $account->credentials)
                                        <div class="alert alert-success py-2 small mb-2"><i class="bi bi-check-circle me-1"></i>A service account key is saved. Paste a new key below only if you want to replace it.</div>
                                    @endif
                                    <textarea class="form-control font-monospace" id="gcp_service_account_key" name="gcp_service_account_key" rows="5" placeholder="Paste the complete Google service account JSON key here" autocomplete="off" spellcheck="false">{{ old('gcp_service_account_key') }}</textarea>
                                    <div class="form-text">{{ $account ? 'Leave blank to keep the currently saved key.' : "Paste the full JSON key content. Encrypted using Laravel's application key." }}</div>
                                </div>
                            </div>
                        </div>
                    </div>

                    @if($account)<div class="mt-4" id="providerEnabledField"><div class="form-check form-switch"><input type="hidden" name="enabled" value="0"><input class="form-check-input" type="checkbox" role="switch" id="enabled" name="enabled" value="1" @checked(old('enabled', $account->enabled))><label class="form-check-label" for="enabled">Enabled for VM groups and provisioning</label></div><div class="form-text" data-aws-disabled-note hidden>
    @if($account && ($account->connectivity_state['provisioned'] ?? false))
        {{ strtoupper($account->provider) }} connectivity is provisioned. Enable to allow VM group assignment.
    @else
        Provision {{ strtoupper($account->provider) }} connectivity first, then enable this account for VM groups.
    @endif
</div></div>@endif
                </div>
                <div class="card-footer bg-white text-end">
                    <a href="{{ route('cloud-accounts.index') }}" class="btn btn-outline-secondary me-2">Cancel</a>
                    @if($account)
                    <button type="button" class="btn btn-outline-info me-2" id="verifyBtn" onclick="verifyAccount()">
                        <i class="bi bi-check-circle me-1"></i><span id="verifyLabel">Verify credentials</span>
                    </button>
                    @endif
                    <button class="btn btn-primary">{{ $account ? 'Update connection' : 'Save connection' }}</button>
                </div>
            </div>
        </form>

        @if($account)
        <div class="card panel-card mt-4">
            <div class="card-header d-flex justify-content-between align-items-center gap-3">
                <div>
                    <h2 class="h5 mb-1">VM groups using this account</h2>
                    <p class="text-secondary small mb-0">
                        @if($account->provider === 'aws')
                            AWS provisioning is not yet available. VM groups cannot be assigned to this account while the adapter is in development.
                        @elseif($account->provider === 'gcp')
                            Each group below provisions Compute Engine instances into this account's GCP project.
                        @else
                            Each group below provisions into this account's subscription.
                        @endif
                    </p>
                </div>
                @if(!in_array($account->provider, ['aws']))
                    @can('create', App\Models\VmGroup::class)<a href="{{ route('groups.create', ['cloud_account_id' => $account->id]) }}" class="btn btn-sm btn-outline-primary flex-shrink-0"><i class="bi bi-plus-lg me-1"></i>Add VM group</a>@endcan
                @endif
            </div>
            @if(!in_array($account->provider, ['aws']) || $account->groups->isNotEmpty())
            <div class="table-responsive"><table class="table align-middle mb-0"><thead><tr><th>Group</th><th>Region</th><th>{{ $account->provider === 'azure' ? 'Azure resource group' : ($account->provider === 'gcp' ? 'GCP project' : 'Resource group') }}</th><th class="text-end">Actions</th></tr></thead><tbody>
                @forelse($account->groups as $group)<tr><td class="fw-semibold">{{ $group->name }}</td><td>{{ $group->region }}</td><td><code>{{ $group->resource_group_name }}</code></td><td class="text-end"><a href="{{ route('groups.edit', $group) }}" class="btn btn-sm btn-outline-secondary">Edit placement</a></td></tr>
                @empty<tr><td colspan="4" class="empty-state">No VM groups are assigned to this cloud account.</td></tr>@endforelse
            </tbody></table></div>
            @endif
        </div>
        @endif
    </div>
</div>

<div class="modal fade" id="cloudAccountHelp" tabindex="-1" aria-labelledby="cloudAccountHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-xl modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div>
                    <div class="eyebrow">CONNECTION GUIDE</div>
                    <h2 class="modal-title h4" id="cloudAccountHelpTitle">How to add a cloud account</h2>
                </div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <ul class="nav nav-pills mb-4" role="tablist">
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $selectedProvider === 'azure' ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#azureHelp" data-provider-help-tab="azure" type="button" role="tab" aria-selected="{{ $selectedProvider === 'azure' ? 'true' : 'false' }}">
                            <i class="bi bi-cloud me-1"></i> Microsoft Azure
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $selectedProvider === 'aws' ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#awsHelp" data-provider-help-tab="aws" type="button" role="tab" aria-selected="{{ $selectedProvider === 'aws' ? 'true' : 'false' }}">
                            <i class="bi bi-clouds me-1"></i> Amazon Web Services
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $selectedProvider === 'mock' ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#simulatorHelp" data-provider-help-tab="mock" type="button" role="tab" aria-selected="{{ $selectedProvider === 'mock' ? 'true' : 'false' }}">
                            <i class="bi bi-laptop me-1"></i> Local simulator
                        </button>
                    </li>
                    <li class="nav-item" role="presentation">
                        <button class="nav-link {{ $selectedProvider === 'gcp' ? 'active' : '' }}" data-bs-toggle="pill" data-bs-target="#gcpHelp" data-provider-help-tab="gcp" type="button" role="tab" aria-selected="{{ $selectedProvider === 'gcp' ? 'true' : 'false' }}">
                            <i class="bi bi-google me-1"></i> Google Cloud
                        </button>
                    </li>
                </ul>

                <div class="tab-content">
                    <div class="tab-pane fade {{ $selectedProvider === 'azure' ? 'show active' : '' }}" id="azureHelp" role="tabpanel" tabindex="0">
                        <div class="alert alert-info">
                            Create a dedicated application/service principal for IntelliconOps. Scope its Azure role to the smallest resource group or subscription boundary that permits the VMs and networking you intend to manage.
                        </div>

                        <div class="row g-4">
                            <div class="col-lg-7">
                                <h3 class="h5">Where each value comes from</h3>
                                <div class="table-responsive">
                                    <table class="table align-middle">
                                        <thead><tr><th>IntelliconOps field</th><th>Azure value</th></tr></thead>
                                        <tbody>
                                            <tr><td><strong>Display name</strong></td><td>Your own friendly label, such as <code>Azure Production</code>.</td></tr>
                                            <tr><td><strong>Tenant ID</strong></td><td>On <em>App registrations → your app → Overview</em>, copy <strong>Directory (tenant) ID</strong> from the Essentials panel.</td></tr>
                                            <tr><td><strong>Subscription ID</strong></td><td>This is not on the App registration page. Open <em>Subscriptions → your subscription → Overview</em> and copy <strong>Subscription ID</strong>.</td></tr>
                                            <tr><td><strong>Client ID</strong></td><td>On the same App registration Overview, copy <strong>Application (client) ID</strong>. Do not use Object ID.</td></tr>
                                            <tr><td><strong>Client secret</strong></td><td>On the App registration page, find the <em>Client credentials</em> section (it's a card below the Essentials panel). Click <strong>Add a certificate or secret</strong> → <em>New client secret</em>, set a description and expiry, then copy the <strong>Value</strong> shown (not the Secret ID). The secret is only shown once, so copy it immediately.</td></tr>
                                            <tr><td><strong>Default VNet resource group</strong></td><td>The resource group containing the existing virtual network, if you want to record a default.</td></tr>
                                        </tbody>
                                    </table>
                                </div>

                                <h3 class="h5 mt-4">Current Azure Portal sequence</h3>
                                <ol class="mb-0">
                                    <li class="mb-3">
                                        <strong>App registration Overview:</strong> in the <em>Essentials</em> panel, copy
                                        <em>Application (client) ID</em> and <em>Directory (tenant) ID</em>. IntelliconOps does
                                        not need the Object ID, Redirect URIs or Application ID URI.
                                    </li>
                                    <li class="mb-3">
                                        <strong>Create the secret:</strong> on the right of the same Overview page, select
                                        <em>Add a certificate or secret</em> beside Client credentials. Open
                                        <em>Client secrets</em>, select <em>New client secret</em>, choose a description and
                                        expiry, then select <em>Add</em>. Copy the new secret's <em>Value</em> immediately.
                                    </li>
                                    <li class="mb-3">
                                        <strong>Find the subscription:</strong> search the portal for <em>Subscriptions</em>,
                                        open the target subscription and copy its Subscription ID from Overview.
                                    </li>
                                    <li>
                                        <strong>Grant cloud access:</strong> open the target subscription or pre-created
                                        resource group, then go to <em>Access control (IAM) → Add → Add role
                                        assignment</em>. Choose the required role, then under Members select
                                        <em>User, group, or service principal</em> and find this app by its display name.
                                        Use the narrowest practical scope.
                                    </li>
                                </ol>
                            </div>

                            <div class="col-lg-5">
                                <div class="card bg-light border-0">
                                    <div class="card-body">
                                        <h3 class="h5">Azure links</h3>
                                        <div class="d-grid gap-2">
                                            <a class="btn btn-outline-primary text-start" href="https://portal.azure.com/" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-2"></i>Open Azure Portal</a>
                                            <a class="btn btn-outline-primary text-start" href="https://portal.azure.com/#view/Microsoft_AAD_RegisteredApps/ApplicationsListBlade" target="_blank" rel="noopener noreferrer"><i class="bi bi-person-badge me-2"></i>App registrations</a>
                                            <a class="btn btn-outline-primary text-start" href="https://portal.azure.com/#view/Microsoft_Azure_Billing/SubscriptionsBladeV2" target="_blank" rel="noopener noreferrer"><i class="bi bi-credit-card me-2"></i>Azure subscriptions</a>
                                            <a class="btn btn-outline-secondary text-start" href="https://learn.microsoft.com/en-us/cli/azure/azure-cli-sp-tutorial-2?view=azure-cli-latest" target="_blank" rel="noopener noreferrer"><i class="bi bi-terminal me-2"></i>Create a service principal</a>
                                            <a class="btn btn-outline-secondary text-start" href="https://learn.microsoft.com/en-us/azure/role-based-access-control/role-assignments-portal" target="_blank" rel="noopener noreferrer"><i class="bi bi-shield-check me-2"></i>Assign Azure roles</a>
                                            <a class="btn btn-outline-secondary text-start" href="https://learn.microsoft.com/en-us/azure/virtual-network/virtual-network-manage-subnet" target="_blank" rel="noopener noreferrer"><i class="bi bi-diagram-3 me-2"></i>Manage VNets and subnets</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="alert alert-warning mt-3 mb-0 small">
                                    Store the secret value securely. Azure does not show it again, and IntelliconOps never displays a saved secret.
                                </div>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade {{ $selectedProvider === 'aws' ? 'show active' : '' }}" id="awsHelp" role="tabpanel" tabindex="0">
                        <div class="alert alert-warning">
                            AWS account registration is available ahead of the provider adapter. Saved AWS accounts remain disabled, so they cannot yet be selected for VM groups or create billable resources.
                        </div>
                        <div class="alert alert-success">
                            <h3 class="h5 alert-heading"><i class="bi bi-cloud-arrow-up me-1"></i>Where does the IAM role ARN come from?</h3>
                            <p class="mb-0"><strong>You do not need to create or know the role ARN beforehand.</strong> The supplied IntelliconOps CloudFormation template creates the role, trust anchor and profile together. When the stack finishes, AWS displays all five ARNs on the <strong>Outputs</strong> tab for you to copy into this form.</p>
                        </div>

                        <div class="row g-4">
                            <div class="col-lg-8">

                                {{-- Step 1: Generate certificates --}}
                                <h3 class="h5">Step 1 — Generate deployment certificates</h3>
                                <p>Run this on the IntelliconOps host. Use a directory outside the repository so private keys are never committed.</p>
                                <div class="bg-dark text-light p-3 rounded font-monospace small mb-3">
                                    cd v1<br>
                                    ./infra/aws/generate-roles-anywhere-certificates.sh \<br>
                                    &nbsp;&nbsp;--output-dir ./aws/intelliconops-aws-identity
                                </div>
                                <p>The script creates four files in the output directory:</p>
                                <div class="table-responsive mb-3">
                                    <table class="table table-sm align-middle">
                                        <thead><tr><th>File</th><th>Purpose</th><th>Upload to AWS?</th></tr></thead>
                                        <tbody>
                                            <tr><td class="font-monospace">root-ca.key</td><td>CA private key</td><td><span class="badge bg-danger">Never</span> — store offline</td></tr>
                                            <tr><td class="font-monospace">root-ca.pem</td><td>CA public certificate</td><td><span class="badge bg-success">Yes</span> — paste as CertificateBundle</td></tr>
                                            <tr><td class="font-monospace">worker.key</td><td>Worker private key</td><td><span class="badge bg-danger">Never</span> — mount into Docker worker only</td></tr>
                                            <tr><td class="font-monospace">worker.pem</td><td>Worker public certificate</td><td><span class="badge bg-danger">Never</span> — mount into Docker worker only</td></tr>
                                        </tbody>
                                    </table>
                                </div>

                                {{-- Step 2: Deploy the CloudFormation stack --}}
                                <h3 class="h5 mt-4">Step 2 — Deploy the CloudFormation stack</h3>

                                <div class="card border-success mb-3">
                                    <div class="card-header bg-success bg-opacity-10 border-success d-flex align-items-center gap-2">
                                        <i class="bi bi-star-fill text-success"></i>
                                        <strong>Recommended: AWS CLI</strong>
                                    </div>
                                    <div class="card-body">
                                        <p class="small">The CLI avoids a known issue where the CloudFormation console can mangle pasted PEM content, causing a <code>RolesAnywhere 400 InvalidRequest</code> error.</p>
                                        <ol class="small mb-2">
                                            <li class="mb-2">
                                                <strong>Check that the AWS CLI is installed.</strong> Run this in a terminal on the IntelliconOps host:
                                                <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">which aws && aws --version</div>
                                                If you see a path and version (v2.x recommended), skip to step 3. If you see <code>command not found</code>, install it:
                                                <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">
                                                    <span class="text-secondary"># Download and install AWS CLI v2 (Linux x86_64)</span><br>
                                                    curl "https://awscli.amazonaws.com/awscli-exe-linux-x86_64.zip" -o /tmp/awscliv2.zip<br>
                                                    unzip -q /tmp/awscliv2.zip -d /tmp<br>
                                                    sudo /tmp/aws/install<br>
                                                    rm -rf /tmp/aws /tmp/awscliv2.zip<br>
                                                    <span class="text-secondary"># Verify installation</span><br>
                                                    aws --version
                                                </div>
                                            </li>
                                            <li class="mb-2">
                                                <strong>Authenticate with AWS.</strong> Choose the method that matches your setup.

                                                <div class="card border-primary mb-2 mt-2">
                                                    <div class="card-header bg-primary bg-opacity-10 border-primary d-flex align-items-center gap-2 py-1">
                                                        <i class="bi bi-key-fill"></i>
                                                        <strong>Access keys — verified working approach</strong>
                                                    </div>
                                                    <div class="card-body small py-2">
                                                        <p class="mb-1"><strong>1. Create an IAM user with administrator access</strong> and generate an access key:</p>
                                                        <ol class="mb-1 small">
                                                            <li>Go to <em>IAM → Users → Create user</em>. Name it (e.g. <code>platform-admin</code>) and attach <strong>AdministratorAccess</strong> policy.</li>
                                                            <li>Open the user → <em>Security credentials → Create access key</em>.</li>
                                                            <li>Choose <strong>Command Line Interface (CLI)</strong>, tick the confirmation, create the key.</li>
                                                            <li>Copy the <strong>Access Key ID</strong> and <strong>Secret Access Key</strong> (shown only once).</li>
                                                        </ol>
                                                        <p class="mb-1"><strong>2. Configure the CLI</strong> on the IntelliconOps host:</p>
                                                        <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">
                                                            aws configure set aws_access_key_id AKIA... --profile intelliconops<br>
                                                            aws configure set aws_secret_access_key "..." --profile intelliconops<br>
                                                            aws configure set region eu-west-2 --profile intelliconops<br>
                                                            aws configure set output json --profile intelliconops
                                                        </div>
                                                        <p class="mb-1"><strong>3. Verify it works:</strong></p>
                                                        <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">
                                                            aws sts get-caller-identity --profile intelliconops
                                                        </div>
                                                        <div class="alert alert-success small mb-0 py-1">
                                                            <strong>Success looks like:</strong> <code>"Arn": "arn:aws:iam::123456789012:user/platform-admin"</code> — your AWS account ID appears in the output. The deploy commands below use <code>--profile intelliconops</code>.
                                                        </div>
                                                    </div>
                                                </div>

                                                <div class="card border-secondary mb-2">
                                                    <div class="card-header bg-light d-flex align-items-center gap-2 py-1">
                                                        <i class="bi bi-people-fill"></i>
                                                        <strong>IAM Identity Center (SSO) — for organisations with AWS Organizations</strong>
                                                    </div>
                                                    <div class="card-body small py-2">
                                                        <p class="mb-1">You need the SSO start URL from your AWS administrator. Check if it's set up:</p>
                                                        <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">aws sso list-instances</div>
                                                        <p class="mb-1">If that returns instances, run <code>aws configure sso</code>. If it returns nothing or an error, use access keys above.</p>
                                                        <div class="table-responsive mt-1 mb-1">
                                                            <table class="table table-sm small align-middle mb-1">
                                                                <thead><tr><th>Prompt</th><th>What to enter</th></tr></thead>
                                                                <tbody>
                                                                    <tr><td><code>SSO session name</code></td><td>Any label, e.g. <code>intelliconops-admin</code></td></tr>
                                                                    <tr><td><code>SSO start URL</code></td><td>From <em>IAM Identity Center → Settings → AWS access portal URL</em>, shaped like <code>https://d-xxxxxxxx.awsapps.com/start</code></td></tr>
                                                                    <tr><td><code>SSO region</code></td><td>The region where Identity Center is enabled, e.g. <code>eu-west-2</code></td></tr>
                                                                    <tr><td><code>SSO registration scopes</code></td><td>Press Enter for the default</td></tr>
                                                                </tbody>
                                                            </table>
                                                        </div>
                                                        <p class="mb-1">The CLI opens your browser. Select the target account and a role with administrator permissions. Then run:</p>
                                                        <div class="bg-dark text-light p-2 rounded font-monospace small mt-1 mb-1">aws sso login --sso-session intelliconops-admin</div>
                                                        <div class="alert alert-warning small mb-0 py-1">
                                                            <strong>If sign-in shows "We couldn't verify your sign-in credentials":</strong> your email may not be registered in IAM Identity Center. An administrator must create your user under <em>IAM Identity Center → Users → Add user</em>. Until then, use access keys instead.
                                                        </div>
                                                    </div>
                                                </div>

                                                Verify your identity with either method:
                                                <div class="bg-dark text-light p-2 rounded font-monospace small mt-1">aws sts get-caller-identity</div>
                                            </li>
                                            <li class="mb-0">
                                                <strong>Run the commands below from the <code>v1</code> directory</strong> on the IntelliconOps host. All paths in the commands are relative to this directory.
                                            </li>
                                        </ol>
                                        <div class="bg-dark text-light p-3 rounded font-monospace small mb-2">
                                            <span class="text-secondary"># Deploy the stack (certificate is read directly from the file)</span><br>
                                            aws cloudformation create-stack \<br>
                                            &nbsp;&nbsp;--region <strong>eu-west-2</strong> \<br>
                                            &nbsp;&nbsp;--stack-name intelliconops-identity \<br>
                                            &nbsp;&nbsp;--template-body file://infra/aws/roles-anywhere.yaml \<br>
                                            &nbsp;&nbsp;--parameters \<br>
                                            &nbsp;&nbsp;&nbsp;&nbsp;ParameterKey=CertificateBundle,ParameterValue=<span class="text-info">"$(cat aws/intelliconops-aws-identity/root-ca.pem)"</span> \<br>
                                            &nbsp;&nbsp;--capabilities CAPABILITY_NAMED_IAM \<br>
                                            &nbsp;&nbsp;<strong>--profile intelliconops</strong><br><br>
                                            <span class="text-secondary"># Wait for the stack to finish</span><br>
                                            aws cloudformation wait stack-create-complete \<br>
                                            &nbsp;&nbsp;--region <strong>eu-west-2</strong> \<br>
                                            &nbsp;&nbsp;--stack-name intelliconops-identity \<br>
                                            &nbsp;&nbsp;<strong>--profile intelliconops</strong><br><br>
                                            <span class="text-secondary"># Retrieve the outputs for Step 3</span><br>
                                            aws cloudformation describe-stacks \<br>
                                            &nbsp;&nbsp;--region <strong>eu-west-2</strong> \<br>
                                            &nbsp;&nbsp;--stack-name intelliconops-identity \<br>
                                            &nbsp;&nbsp;<strong>--profile intelliconops</strong> \<br>
                                            &nbsp;&nbsp;--query "Stacks[0].Outputs"
                                        </div>
                                        <p class="small text-secondary mb-0">Replace <strong>eu-west-2</strong> with your chosen AWS region throughout. IAM Roles Anywhere is available in most commercial regions.</p>
                                    </div>
                                </div>

                                <div class="card border-secondary mb-3">
                                    <div class="card-header bg-light d-flex align-items-center gap-2">
                                        <i class="bi bi-window-sidebar"></i>
                                        <strong>Alternative: AWS Console</strong>
                                    </div>
                                    <div class="card-body">
                                        <p class="small">If you prefer the console, follow these steps carefully to avoid the <code>RolesAnywhere 400</code> error:</p>
                                        <ol class="small">
                                            <li class="mb-1">Sign in with an authorised AWS administrator, SSO or deployment role—never root access keys.</li>
                                            <li class="mb-1">Select the region IntelliconOps will use, then open <em>CloudFormation → Stacks → Create stack → With new resources</em>.</li>
                                            <li class="mb-1">Choose <em>Upload a template file</em> and select <code>infra/aws/roles-anywhere.yaml</code>.</li>
                                            <li class="mb-1">Enter stack name <code>intelliconops-identity</code>. Keep <code>DeploymentName</code> as <code>intelliconops</code>.</li>
                                            <li class="mb-1">For <code>CertificateBundle</code>, paste the <strong>complete</strong> contents of <code>root-ca.pem</code>, including the <code>-----BEGIN CERTIFICATE-----</code> and <code>-----END CERTIFICATE-----</code> lines. Make sure there is no leading or trailing whitespace.</li>
                                            <li class="mb-1">Keep the default issuer and workload common names. Leave <code>WorkloadPermissionsPolicyArn</code> blank for identity-only testing.</li>
                                            <li class="mb-1">Review the change set. Acknowledge the IAM capability, then choose <em>Submit</em>.</li>
                                        </ol>
                                        <div class="alert alert-warning small mb-0">
                                            <strong>If you see <code>RolesAnywhere, Status Code: 400, HandlerErrorCode: InvalidRequest</code>:</strong> the console has corrupted the pasted certificate. Delete the failed stack, then use the AWS CLI method above—it reads the PEM file directly and avoids all pasting issues.
                                        </div>
                                    </div>
                                </div>

                                {{-- Step 2b: Troubleshooting --}}
                                <h3 class="h5 mt-4">Troubleshooting</h3>
                                <div class="accordion mb-3" id="awsTroubleshooting">
                                    <div class="accordion-item">
                                        <h4 class="accordion-header"><button class="accordion-button collapsed small" type="button" data-bs-toggle="collapse" data-bs-target="#awsTs1">RolesAnywhere 400 InvalidRequest</button></h4>
                                        <div class="accordion-collapse collapse" id="awsTs1" data-bs-parent="#awsTroubleshooting">
                                            <div class="accordion-body small">
                                                <p class="mb-1"><strong>Cause:</strong> The most common cause is the CloudFormation console corrupting pasted PEM content. The certificate bytes arrive mangled and RolesAnywhere rejects them.</p>
                                                <p class="mb-1"><strong>Fix:</strong> Use the AWS CLI method above. It reads the PEM file verbatim with no copy-paste involved.</p>
                                                <p class="mb-0"><strong>Also check:</strong> If a previous failed stack left behind a trust anchor, delete it with <code>aws rolesanywhere list-trust-anchors --region eu-west-2 --profile intelliconops</code> and <code>aws rolesanywhere delete-trust-anchor</code> before retrying.</p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="accordion-item">
                                        <h4 class="accordion-header"><button class="accordion-button collapsed small" type="button" data-bs-toggle="collapse" data-bs-target="#awsTs2">Stack rolls back with CREATE_FAILED</button></h4>
                                        <div class="accordion-collapse collapse" id="awsTs2" data-bs-parent="#awsTroubleshooting">
                                            <div class="accordion-body small">
                                                <p class="mb-1"><strong>Cause:</strong> The deploying IAM principal lacks permission to create IAM roles or RolesAnywhere resources.</p>
                                                <p class="mb-0"><strong>Fix:</strong> Attach <code>IAMFullAccess</code> and <code>RolesAnywhereFullAccess</code> to your deployment role, or use an account with AdministratorAccess for this one-time bootstrap.</p>
                                            </div>
                                        </div>
                                    </div>
                                    <div class="accordion-item">
                                        <h4 class="accordion-header"><button class="accordion-button collapsed small" type="button" data-bs-toggle="collapse" data-bs-target="#awsTs3">Trust anchor name already exists</button></h4>
                                        <div class="accordion-collapse collapse" id="awsTs3" data-bs-parent="#awsTroubleshooting">
                                            <div class="accordion-body small">
                                                <p class="mb-1"><strong>Cause:</strong> A previous stack created the trust anchor <code>intelliconops-docker-ca</code>. Deleted CloudFormation stacks do not always clean up RolesAnywhere resources.</p>
                                                <p class="mb-1"><strong>Fix A:</strong> Delete it manually: <code>aws rolesanywhere list-trust-anchors --region eu-west-2 --profile intelliconops</code>, then <code>aws rolesanywhere delete-trust-anchor --trust-anchor-id &lt;id&gt;</code>. Do the same for the profile with <code>aws rolesanywhere list-profiles</code>.</p>
                                                <p class="mb-0"><strong>Fix B:</strong> Use a different <code>DeploymentName</code> parameter when creating the stack.</p>
                                            </div>
                                        </div>
                                    </div>
                                </div>

                                {{-- Step 3: Copy outputs --}}
                                <h3 class="h5 mt-4">Step 3 — Copy the stack outputs into this form</h3>
                                <div class="table-responsive">
                                    <table class="table align-middle">
                                        <thead><tr><th>IntelliconOps field</th><th>CloudFormation output</th></tr></thead>
                                        <tbody>
                                            <tr><td><strong>AWS account ID</strong></td><td><code>AccountId</code> — the 12-digit target account.</td></tr>
                                            <tr><td><strong>Default AWS region</strong></td><td><code>Region</code> — exactly the region where you created the stack.</td></tr>
                                            <tr><td><strong>IAM Roles Anywhere role ARN</strong></td><td><code>RoleArn</code> — shaped like <code>arn:aws:iam::123456789012:role/intelliconops-worker</code>.</td></tr>
                                            <tr><td><strong>Roles Anywhere trust-anchor ARN</strong></td><td><code>TrustAnchorArn</code>.</td></tr>
                                            <tr><td><strong>Roles Anywhere profile ARN</strong></td><td><code>ProfileArn</code>.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                                <div class="alert alert-info small mt-3 mb-0"><strong>No AWS access keys or External ID:</strong> the worker certificate is exchanged for short-lived credentials through IAM Roles Anywhere. The administrator or SSO session is used only to authorise the CloudFormation bootstrap.</div>
                            </div>

                            {{-- Sidebar --}}
                            <div class="col-lg-4">
                                <div class="card border-primary mb-3"><div class="card-body">
                                    <h3 class="h5">Finding the outputs</h3>
                                    <p class="small"><strong>CLI:</strong> run the <code>aws cloudformation describe-stacks</code> command shown above.</p>
                                    <p class="small mb-0"><strong>Console:</strong> open <em>CloudFormation → Stacks → intelliconops-identity → Outputs</em>. Copy the value—not the output key—from each row.</p>
                                </div></div>
                                <div class="card bg-light border-0"><div class="card-body">
                                    <h3 class="h5">AWS links</h3>
                                    <div class="d-grid gap-2">
                                        <a class="btn btn-outline-primary text-start" href="https://console.aws.amazon.com/cloudformation/home#/stacks/create" target="_blank" rel="noopener noreferrer"><i class="bi bi-cloud-arrow-up me-2"></i>Open CloudFormation</a>
                                        <a class="btn btn-outline-primary text-start" href="https://console.aws.amazon.com/rolesanywhere/home" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-2"></i>Open IAM Roles Anywhere</a>
                                        <a class="btn btn-outline-secondary text-start" href="https://docs.aws.amazon.com/rolesanywhere/latest/userguide/getting-started.html" target="_blank" rel="noopener noreferrer"><i class="bi bi-person-badge me-2"></i>Roles Anywhere setup</a>
                                        <a class="btn btn-outline-secondary text-start" href="https://docs.aws.amazon.com/rolesanywhere/latest/userguide/credential-helper.html" target="_blank" rel="noopener noreferrer"><i class="bi bi-shield-check me-2"></i>AWS signing helper</a>
                                        <a class="btn btn-outline-secondary text-start" href="https://docs.aws.amazon.com/IAM/latest/UserGuide/best-practices.html" target="_blank" rel="noopener noreferrer"><i class="bi bi-book me-2"></i>IAM security guidance</a>
                                    </div>
                                </div></div>
                                <div class="alert alert-danger small mt-3 mb-0"><strong>Never enter AWS root-user credentials.</strong> IntelliconOps is designed to use a scoped role and temporary credentials.</div>
                            </div>
                        </div>
                    </div>

                    <div class="tab-pane fade {{ $selectedProvider === 'mock' ? 'show active' : '' }}" id="simulatorHelp" role="tabpanel" tabindex="0">
                        <h3 class="h5">Safe local testing</h3>
                        <p>The local simulator exercises approvals, queues, job events and lifecycle actions without contacting a cloud provider or creating billable resources.</p>
                        <div class="card bg-light border-0">
                            <div class="card-body">
                                <dl class="row mb-0">
                                    <dt class="col-sm-4">Display name</dt><dd class="col-sm-8">Any friendly label.</dd>
                                    <dt class="col-sm-4">Provider</dt><dd class="col-sm-8"><code>Local simulator</code></dd>
                                    <dt class="col-sm-4">All ID and secret fields</dt><dd class="col-sm-8">Leave blank.</dd>
                                </dl>
                            </div>
                        </div>
                        <p class="text-secondary small mt-3 mb-0">AWS account registration is now available, with its provisioning adapter next on the roadmap. Other providers will follow their own adapter lifecycle.</p>
                    </div>

                    <div class="tab-pane fade {{ $selectedProvider === 'gcp' ? 'show active' : '' }}" id="gcpHelp" role="tabpanel" tabindex="0">
                        <div class="alert alert-info">
                            Create a dedicated service account for IntelliconOps with the minimum permissions needed to manage Compute Engine instances in your project.
                        </div>
                        <div class="row g-4">
                            <div class="col-lg-7">
                                <h3 class="h5">Where each value comes from</h3>
                                <div class="table-responsive">
                                    <table class="table align-middle">
                                        <thead><tr><th>IntelliconOps field</th><th>GCP value</th></tr></thead>
                                        <tbody>
                                            <tr><td><strong>Project ID</strong></td><td>In the GCP Console header or via <code>gcloud config get-value project</code>. This is the project <em>ID</em>, not the display name or number.</td></tr>
                                            <tr><td><strong>Default region</strong></td><td>The GCP region where instances will be created by default, e.g. <code>europe-west2</code>.</td></tr>
                                            <tr><td><strong>Service account email</strong></td><td>In <em>IAM & Admin → Service accounts</em>, copy the email address of the IntelliconOps service account.</td></tr>
                                            <tr><td><strong>JSON key</strong></td><td>On the service account, go to <em>Keys → Add key → Create new key</em>, choose JSON, and paste the downloaded file content here.</td></tr>
                                        </tbody>
                                    </table>
                                </div>
                                <h3 class="h5 mt-4">Required IAM roles</h3>
                                <ul class="mb-0">
                                    <li><strong>Compute Instance Admin (v1)</strong> — create, start, stop, delete instances</li>
                                    <li><strong>Service Account User</strong> — allow the service account to attach to VMs</li>
                                    <li><strong>Compute Network Viewer</strong> — list VPC subnets</li>
                                </ul>
                            </div>
                            <div class="col-lg-5">
                                <div class="card bg-light border-0">
                                    <div class="card-body">
                                        <h3 class="h5">GCP links</h3>
                                        <div class="d-grid gap-2">
                                            <a class="btn btn-outline-primary text-start" href="https://console.cloud.google.com/" target="_blank" rel="noopener noreferrer"><i class="bi bi-box-arrow-up-right me-2"></i>Open GCP Console</a>
                                            <a class="btn btn-outline-primary text-start" href="https://console.cloud.google.com/iam-admin/serviceaccounts" target="_blank" rel="noopener noreferrer"><i class="bi bi-person-badge me-2"></i>Service accounts</a>
                                            <a class="btn btn-outline-secondary text-start" href="https://cloud.google.com/iam/docs/creating-managing-service-accounts" target="_blank" rel="noopener noreferrer"><i class="bi bi-book me-2"></i>Create a service account</a>
                                            <a class="btn btn-outline-secondary text-start" href="https://cloud.google.com/compute/docs/access/iam" target="_blank" rel="noopener noreferrer"><i class="bi bi-shield-check me-2"></i>Compute Engine IAM roles</a>
                                        </div>
                                    </div>
                                </div>
                                <div class="alert alert-warning mt-3 mb-0 small">
                                    Store the JSON key securely. Delete it from GCP after rotating, and never commit it to source control.
                                </div>
                            </div>
                        </div>
                    </div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-primary" data-bs-dismiss="modal">Back to the form</button>
            </div>
        </div>
    </div>
</div>

@push('styles')
<style>
@keyframes spin { from { transform: rotate(0deg); } to { transform: rotate(360deg); } }
.spin { animation: spin 1s linear infinite; display: inline-block; }
</style>
@endpush

@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', () => {
    const providerSelect = document.querySelector('[data-provider-selector]');
    const providerFields = document.querySelectorAll('[data-provider-field]');
    const providerTabs = document.querySelectorAll('[data-provider-tab]');
    const providerHelpTabs = document.querySelectorAll('[data-provider-help-tab]');
    const enabledCheckbox = document.getElementById('enabled');
    const connectivityNote = document.querySelector('[data-aws-disabled-note]');
    const helpModal = document.getElementById('cloudAccountHelp');
    const connectivityReady = {{ $account && in_array($account->provider, ['aws','gcp']) ? (($account->connectivity_state['provisioned'] ?? false) ? 'true' : 'false') : 'true' }};

    document.querySelectorAll('[data-bs-toggle="tooltip"]').forEach((element) => {
        new bootstrap.Tooltip(element);
    });

    const syncProviderFields = () => {
        const provider = providerSelect.value;

        providerFields.forEach((field) => {
            const active = field.dataset.providerField === provider;
            field.querySelectorAll('input, select, textarea').forEach((input) => {
                input.disabled = !active;
                input.required = active && input.hasAttribute('data-provider-required');
            });
        });

        if (enabledCheckbox) {
            const needsConnectivity = provider === 'aws' || provider === 'gcp';
            if (needsConnectivity && !connectivityReady) {
                enabledCheckbox.disabled = true;
                enabledCheckbox.checked = false;
            } else if (needsConnectivity) {
                enabledCheckbox.disabled = false;
            } else {
                enabledCheckbox.disabled = false;
            }
            if (connectivityNote) connectivityNote.hidden = !needsConnectivity || connectivityReady;
        }
    };

    const syncProviderHelp = () => {
        const helpTab = [...providerHelpTabs].find((tab) => tab.dataset.providerHelpTab === providerSelect.value);
        if (helpTab) bootstrap.Tab.getOrCreateInstance(helpTab).show();
    };

    providerTabs.forEach((tab) => {
        tab.addEventListener('show.bs.tab', () => {
            providerSelect.value = tab.dataset.providerTab;
            syncProviderFields();
        });
        tab.addEventListener('click', () => syncProviderHelp());
    });

    if (helpModal) helpModal.addEventListener('show.bs.modal', syncProviderHelp);

    syncProviderFields();
});

@if($account)
async function verifyAccount() {
    const btn = document.getElementById('verifyBtn');
    const label = document.getElementById('verifyLabel');
    const icon = btn.querySelector('i');
    const originalText = label.textContent;
    const originalIcon = icon.className;

    btn.disabled = true;
    label.textContent = 'Verifying...';
    icon.className = 'bi bi-arrow-repeat spin';

    try {
        const resp = await fetch('{{ route('cloud-accounts.verify', $account) }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content,
                'Accept': 'application/json',
            },
        });

        const result = await resp.json();

        if (result.ok) {
            label.textContent = '✓ Verified';
            icon.className = 'bi bi-check-circle-fill';
            btn.classList.remove('btn-outline-info');
            btn.classList.add('btn-outline-success');
        } else {
            label.textContent = '✗ ' + (result.message || 'Verification failed');
            icon.className = 'bi bi-exclamation-triangle-fill';
            btn.classList.remove('btn-outline-info');
            btn.classList.add('btn-outline-danger');
        }
    } catch (err) {
        label.textContent = '✗ Network error';
        icon.className = 'bi bi-exclamation-triangle-fill';
        btn.classList.remove('btn-outline-info');
        btn.classList.add('btn-outline-danger');
    }

    btn.disabled = false;

    // Reset after 10 seconds
    setTimeout(() => {
        label.textContent = originalText;
        icon.className = originalIcon;
        btn.classList.remove('btn-outline-success', 'btn-outline-danger');
        btn.classList.add('btn-outline-info');
    }, 10000);
}
@endif
</script>
@endpush
@endsection
