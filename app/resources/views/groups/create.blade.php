@extends('layouts.app')
@section('title', 'New VM group')
@section('content')
<div class="row justify-content-center"><div class="col-xl-8"><div class="d-flex justify-content-between align-items-start gap-3 mb-4"><div><div class="eyebrow">ADMINISTRATION</div><h1 class="page-title">Create VM group</h1></div><button type="button" class="btn btn-outline-primary flex-shrink-0" data-bs-toggle="modal" data-bs-target="#vmGroupHelp"><i class="bi bi-question-circle me-1"></i>Help</button></div>
<form method="post" action="{{ route('groups.store') }}">@csrf<div class="card panel-card"><div class="card-body p-4 row g-3">
<div class="col-md-6"><label class="form-label">Name</label><input class="form-control" name="name" value="{{ old('name') }}" required></div><div class="col-md-6"><label class="form-label">Owner</label><select class="form-select" name="owner_user_id">@foreach($owners as $owner)<option value="{{ $owner->id }}">{{ $owner->name }}</option>@endforeach</select></div>
<div class="col-12"><label class="form-label">Description</label><textarea class="form-control" name="description">{{ old('description') }}</textarea></div><div class="col-md-6"><label class="form-label">Cloud account / subscription</label><select class="form-select" name="cloud_account_id">@foreach($accounts as $account)<option value="{{ $account->id }}" @selected((int) old('cloud_account_id', $selectedAccountId) === $account->id)>{{ $account->name }} ({{ $account->provider }}{{ $account->provider === 'azure' && $account->subscription_id ? ' · '.$account->subscription_id : ($account->provider === 'gcp' && ($account->settings['gcp_project_id'] ?? null) ? ' · '.$account->settings['gcp_project_id'] : ($account->provider === 'aws' && ($account->settings['aws_default_region'] ?? null) ? ' · '.$account->settings['aws_default_region'] : '')) }}){{ ! $account->enabled ? ' [disabled]' : '' }}</option>@endforeach</select></div><div class="col-md-6"><label class="form-label">Region</label><select class="form-select" name="region" id="region" required></select></div>
<div class="col-md-8"><label class="form-label" id="rgLabel">Resource group name</label><input class="form-control" name="resource_group_name" id="resource_group_name" value="{{ old('resource_group_name') }}" placeholder="rg-project-environment" required></div><div class="col-md-4"><label class="form-label">Monthly budget</label><div class="input-group"><span class="input-group-text">£</span><input type="number" step=".01" min="0" class="form-control" name="monthly_budget" value="{{ old('monthly_budget') }}"></div></div>
</div><div class="card-footer bg-white text-end"><a href="{{ route('groups.index') }}" class="btn btn-outline-secondary me-2">Cancel</a><button class="btn btn-primary">Create group</button></div></div></form></div></div>

<div class="modal fade" id="vmGroupHelp" tabindex="-1" aria-labelledby="vmGroupHelpTitle" aria-hidden="true">
    <div class="modal-dialog modal-lg modal-dialog-scrollable">
        <div class="modal-content border-0 shadow">
            <div class="modal-header">
                <div><div class="eyebrow" id="helpEyebrow">CLOUD PLACEMENT</div><h2 class="modal-title h4" id="vmGroupHelpTitle">Group placement</h2></div>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body p-4">
                <div class="alert alert-info" id="helpAlert">
                    <strong>Creating this form does not immediately contact the cloud provider.</strong> It creates the VM group, membership boundary and intended placement in IntelliconOps.
                </div>
                <h3 class="h5">What happens automatically</h3>
                <ol id="helpSteps">
                    <li class="mb-2">Select the cloud account that contains the target subscription.</li>
                    <li class="mb-2">Enter the required placement name and region.</li>
                    <li>When the first VM build runs, the Python worker creates or reuses that placement, then creates the VM resources inside it.</li>
                </ol>
                <h3 class="h5 mt-4">Creating it manually is optional</h3>
                <p id="helpManual">You may pre-create it for governance, role assignments, policy, tags or locks. Use the same name and region entered in this form. IntelliconOps will then reuse it during provisioning.</p>
                <div class="d-grid d-sm-flex gap-2" id="helpLinks"></div>
                <div class="alert alert-warning small mt-4 mb-0" id="helpWarning"></div>
            </div>
            <div class="modal-footer"><button type="button" class="btn btn-primary" data-bs-dismiss="modal">Back to the form</button></div>
        </div>
    </div>
</div>
        </div>
    </div>
</div>
@endsection
@push('scripts')
<script>
document.addEventListener('DOMContentLoaded', function () {
    const regionSelect = document.getElementById('region');
    const accountSelect = document.querySelector('select[name="cloud_account_id"]');
    const rgLabel = document.getElementById('rgLabel');
    const rgInput = document.getElementById('resource_group_name');
    const allProviderRegions = @json($providers ?? []);
    const accountRegions = @json($accountRegions ?? []);

    // Help modal elements
    const helpEyebrow = document.getElementById('helpEyebrow');
    const helpAlert = document.getElementById('helpAlert');
    const helpSteps = document.getElementById('helpSteps');
    const helpManual = document.getElementById('helpManual');
    const helpLinks = document.getElementById('helpLinks');
    const helpWarning = document.getElementById('helpWarning');

    // Provider-specific content
    const helpContent = {
        azure: {
            eyebrow: 'AZURE PLACEMENT',
            alert: '<strong>Creating this form does not immediately contact Azure.</strong> It creates the VM group, membership boundary and intended Azure placement in IntelliconOps.',
            steps: '<li class="mb-2">Select the Azure cloud account that contains the target subscription.</li><li class="mb-2">Enter the required Azure Resource Group name and region.</li><li>When the first VM build runs, the Python Azure worker creates or reuses that Resource Group, then creates the VM resources inside it.</li>',
            manual: 'You may pre-create the Resource Group for governance, role assignments, policy, tags or locks. Use the same subscription, name and region entered in this form.',
            links: '<a class="btn btn-outline-primary" href="https://portal.azure.com/#view/HubsExtension/BrowseResourceGroups" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-2"></i>Open Azure Resource Groups</a><a class="btn btn-outline-secondary" href="https://docs.aws.amazon.com/AWSEC2/latest/UserGuide/ec2-resource-groups.html" target="_blank" rel="noopener" style="display:none"></a>',
            warning: 'An Azure Resource Group is different from a Microsoft Entra security group. This form expects a <strong>Resource Group</strong> for the VMs and related network resources.',
            rgLabel: 'Resource group name',
            rgPlaceholder: 'rg-project-environment',
        },
        aws: {
            eyebrow: 'AWS PLACEMENT',
            alert: '<strong>Creating this form does not immediately contact AWS.</strong> All AWS infrastructure (VPC, subnets, router) is already provisioned via the Connectivity page.',
            steps: '<li class="mb-2">Select the AWS cloud account whose VPC will host these VMs.</li><li class="mb-2">Enter a descriptive name (e.g. "production", "staging") and the AWS region.</li><li>When you build a VM, it is placed in the workload subnet of the provisioned VPC. The name you enter here groups related VMs together.</li>',
            manual: 'Nothing to create in AWS. The Connectivity page already provisioned the VPC, subnets, NAT gateway, and WireGuard router.',
            links: '<a class="btn btn-outline-primary" href="https://eu-west-2.console.aws.amazon.com/vpcconsole/home?region=eu-west-2#vpcs" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-2"></i>View provisioned VPC</a>',
            warning: 'This is NOT a security group, key pair, or IAM role. It is simply a descriptive label to organise VMs within the VPC you already provisioned.',
            rgLabel: 'Placement name',
            rgPlaceholder: 'e.g. production or staging',
        },
        gcp: {
            eyebrow: 'GCP PLACEMENT',
            alert: '<strong>Creating this form does not immediately contact GCP.</strong> It creates the VM group, membership boundary and intended GCP placement in IntelliconOps.',
            steps: '<li class="mb-2">Select the GCP cloud account.</li><li class="mb-2">Enter the GCP Project ID and region.</li><li>When the first VM build runs, the Python GCP worker creates resources in the selected project.</li>',
            manual: 'You may pre-create the GCP project. Use the same project ID and region entered in this form.',
            links: '<a class="btn btn-outline-primary" href="https://console.cloud.google.com/" target="_blank" rel="noopener"><i class="bi bi-box-arrow-up-right me-2"></i>Open GCP Console</a>',
            warning: 'Enter the GCP Project ID where VMs and related resources will be created.',
            rgLabel: 'Project ID',
            rgPlaceholder: 'my-gcp-project',
        },
        mock: {
            eyebrow: 'SIMULATOR',
            alert: '<strong>No cloud resources are created.</strong> The local simulator is for testing only.',
            steps: '<li class="mb-2">Select the simulator account.</li><li class="mb-2">Enter a group name.</li><li>Simulated VMs are created locally with no cloud cost.</li>',
            manual: 'No cloud resources. This group is for local testing.',
            links: '',
            warning: 'Simulator only — no cloud provider is contacted.',
            rgLabel: 'Group name',
            rgPlaceholder: 'sim-group',
        },
    };

    if (regionSelect && accountSelect) {
        const accountProviders = @json($accountProviders ?? []);

        function updateProviderUI() {
            const acctId = accountSelect.value;
            const provider = accountProviders[acctId] || 'azure';
            const regions = (allProviderRegions[provider] || {}).regions || ['uksouth'];
            const oldValue = @json(old('region'));
            const current = oldValue || accountRegions[acctId] || regions[0];
            const hc = helpContent[provider] || helpContent.azure;

            // Update region dropdown
            regionSelect.innerHTML = '';
            regions.forEach(r => {
                const opt = document.createElement('option');
                opt.value = r;
                opt.textContent = r;
                if (r === current) opt.selected = true;
                regionSelect.appendChild(opt);
            });

            // Update resource group field
            if (rgLabel) rgLabel.textContent = hc.rgLabel;
            if (rgInput) rgInput.placeholder = hc.rgPlaceholder;

            // Update help modal
            if (helpEyebrow) helpEyebrow.textContent = hc.eyebrow;
            if (helpAlert) helpAlert.innerHTML = hc.alert;
            if (helpSteps) helpSteps.innerHTML = hc.steps;
            if (helpManual) helpManual.innerHTML = hc.manual;
            if (helpLinks) helpLinks.innerHTML = hc.links;
            if (helpWarning) helpWarning.innerHTML = hc.warning;
        }

        accountSelect.addEventListener('change', updateProviderUI);
        updateProviderUI();
    }
});
</script>
@endpush
