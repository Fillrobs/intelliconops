@extends('layouts.app')
@section('title', 'Request VM')
@section('content')
<div class="row justify-content-center">
<div class="col-xl-9">
    <div class="mb-4">
        <div class="eyebrow">NEW BUILD</div>
        <h1 class="page-title">Request a virtual machine</h1>
        <p class="text-secondary">Choose a target platform, then configure the build.</p>
    </div>

    @if(session('error'))<div class="alert alert-danger d-flex align-items-center gap-2"><i class="bi bi-exclamation-circle-fill"></i>{{ session('error') }}</div>@endif

    <ul class="nav nav-pills mb-4" id="createModeTab" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link {{ $groups->isEmpty() ? '' : 'active' }}" id="public-tab" data-bs-toggle="pill" data-bs-target="#pane-public" type="button" role="tab" aria-controls="pane-public" aria-selected="{{ $groups->isEmpty() ? 'false' : 'true' }}">Public Cloud</button>
        </li>
        @if($hypervTargets->isNotEmpty())
        <li class="nav-item" role="presentation">
            <button class="nav-link {{ $groups->isEmpty() ? 'active' : '' }}" id="private-tab" data-bs-toggle="pill" data-bs-target="#pane-private" type="button" role="tab" aria-controls="pane-private" aria-selected="{{ $groups->isEmpty() ? 'true' : 'false' }}">Private Cloud / Virtualisation</button>
        </li>
        @endif
    </ul>

    <div class="tab-content">
    <div class="tab-pane fade {{ $groups->isEmpty() ? '' : 'show active' }}" id="pane-public" role="tabpanel" aria-labelledby="public-tab">

    @if($blueprint)
    <div class="alert alert-info d-flex align-items-center gap-3 mb-3">
        <i class="bi {{ $blueprint->icon ?? 'bi-box' }} fs-4"></i>
        <div>
            <strong>Blueprint: {{ $blueprint->label }}</strong> <span class="badge bg-info ms-1">{{ strtoupper($blueprint->provider) }}</span>
            <span class="d-block small">v{{ $blueprint->requestableVersion()?->version }} — fields are pre-filled from this blueprint. You can adjust any value before submitting.</span>
        </div>
    </div>
    @endif

    <form method="post" action="{{ route('virtual-machines.store') }}">@csrf
        @if($blueprint)
        <input type="hidden" name="blueprint_id" value="{{ $blueprint->id }}">
        @if($blueprint->requestableVersion()?->approved_review_id)
        <input type="hidden" name="blueprint_version_id" value="{{ $blueprint->requestableVersion()->id }}">
        <input type="hidden" name="bundle_checksum" value="{{ $blueprint->requestableVersion()->bundle_checksum }}">
        @endif
        @endif
        <div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Placement</h2></div><div class="card-body p-4 row g-3">
            <div class="col-md-6"><label class="form-label">VM group</label><select name="vm_group_id" id="vm_group_id" class="form-select" required>@foreach($groups as $group)<option value="{{ $group->id }}" data-provider="{{ $group->cloudAccount->provider }}" data-sizes-url="{{ route('groups.vm-sizes', $group) }}" data-preflight-url="{{ route('groups.preflight', $group) }}" @selected((int) old('vm_group_id', $selectedGroupId) === $group->id)>{{ $group->name }} · {{ $group->cloudAccount->name }}</option>@endforeach</select><div class="form-text">Group owners are notified when member approval is required.</div></div>
            <div class="col-md-6"><label class="form-label">Hostname</label><input name="name" value="{{ old('name', $defaults['name'] ?? '') }}" class="form-control" placeholder="test-web-01" pattern="[a-z][a-z0-9\-]{2,62}" required></div>
        </div></div>
        <div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Compute profile</h2></div><div class="card-body p-4 row g-3">
            <div class="col-md-6"><label class="form-label" id="sizeLabel">VM size</label><select name="size" id="vm_size" class="form-select" data-current-size="{{ old('size', $defaults['size'] ?? 'Standard_D2s_v3') }}" required disabled><option>Checking availability…</option></select><div id="vm_size_help" class="form-text">Sizes are filtered for the selected cloud account and region.</div></div>
            <div class="col-md-6"><label class="form-label">OS disk (GB)</label><input type="number" min="1" max="32768" name="os_disk_gb" value="{{ old('os_disk_gb', $defaults['os_disk_gb'] ?? 30) }}" class="form-control" required><div id="os_disk_help" class="form-text">Minimum depends on the selected cloud provider.</div></div>
            <div class="col-12"><label class="form-label" id="imageLabel">Image</label><input name="image" class="form-control font-monospace" id="image_field" value="{{ old('image', $defaults['image'] ?? '') }}" placeholder="Canonical:ubuntu-24_04-lts:server:latest" required><div id="image_help" class="form-text">Azure URN format: Publisher:Offer:SKU:Version.</div></div>
        </div></div>
        <div class="card panel-card mb-4"><div class="card-header"><h2 class="h5 mb-0">Network and configuration</h2></div><div class="card-body p-4 row g-3">
            <div class="col-12"><label class="form-label" id="subnetLabel">Subnet <span id="subnet_requirement" class="text-secondary">(required for Azure)</span></label>
                <select name="subnet_id" id="subnet_select" class="form-select font-monospace" disabled><option>Select a VM group first…</option></select>
                <div class="form-text">Or enter a subnet resource ID manually:</div>
                <input name="subnet_id_manual" id="subnet_id_manual" class="form-control font-monospace mt-1" value="{{ old('subnet_id', $defaults['subnet_id'] ?? '') }}" placeholder="/subscriptions/.../resourceGroups/.../providers/Microsoft.Network/virtualNetworks/.../subnets/default" style="display:none;">
                <div class="form-check form-switch mt-1"><input type="checkbox" class="form-check-input" id="subnet_manual_toggle"><label class="form-check-label small" for="subnet_manual_toggle">Enter resource ID manually</label></div>
            </div>
            <div class="col-md-6"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" name="public_ip" value="1" id="public_ip" @checked(old('public_ip', $defaults['public_ip'] ?? false))><label class="form-check-label" for="public_ip">Allocate a public IP</label></div></div>
            <div class="col-md-6"><div class="form-check form-switch"><input type="checkbox" class="form-check-input" name="run_ansible" value="1" id="run_ansible" @checked(old('run_ansible', $defaults['run_ansible'] ?? false))><label class="form-check-label" for="run_ansible">Run baseline Ansible playbook</label></div></div>
        </div></div>
        @error('preflight')<div class="alert alert-danger">{{ $message }}</div>@enderror
        <div class="card panel-card mb-4"><div class="card-header d-flex justify-content-between align-items-center"><div><h2 class="h5 mb-0" id="preflightTitle">Preflight</h2><p class="small text-secondary mb-0" id="preflightDesc">Read-only checks for placement, quota, image, network and permissions.</p></div><button type="button" id="run_preflight" class="btn btn-outline-primary"><i class="bi bi-shield-check me-1"></i>Run preflight</button></div><div class="card-body p-4"><div id="preflight_results" class="text-secondary">Run preflight to inspect the proposed build. Checks are repeated when you submit.</div></div></div>
        <div class="card panel-card mb-4"><div class="card-header d-flex justify-content-between align-items-center"><div><h2 class="h5 mb-0">Estimated monthly cost</h2><p class="small text-secondary mb-0" id="costSource">Retail pay-as-you-go prices from the Azure Retail Prices API.</p></div><button type="button" id="refresh_cost" class="btn btn-outline-secondary btn-sm"><i class="bi bi-arrow-repeat me-1"></i> Refresh</button></div><div class="card-body p-4" id="cost_estimate_container"><div id="cost_estimate" class="text-secondary">Select a VM size and disk size, then click <strong>Refresh</strong> to see a cost estimate.</div></div></div>
        <div class="d-flex justify-content-end gap-2"><a class="btn btn-outline-secondary" href="{{ route('virtual-machines.index') }}">Cancel</a><button class="btn btn-primary"><i class="bi bi-send me-1"></i> Submit build request</button></div>
    </form>
    </div>

    @if($hypervTargets->isNotEmpty())
    <div class="tab-pane fade {{ $groups->isEmpty() ? 'show active' : '' }}" id="pane-private" role="tabpanel" aria-labelledby="private-tab">
        <form method="post" action="{{ route('virtual-machines.store-hyperv') }}">@csrf
            <div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Infrastructure target</h2></div><div class="card-body p-4 row g-3">
                <div class="col-md-6">
                    <label class="form-label">Target</label>
                    <select name="cloud_target_id" class="form-select" required>
                        @foreach($hypervTargets as $target)
                        <option value="{{ $target->id }}">{{ $target->name }}</option>
                        @endforeach
                    </select>
                    <div class="form-text">Hyper-V is provisioned through the on-host agent.</div>
                </div>
                <div class="col-md-6">
                    <label class="form-label">Name</label>
                    <input name="name" class="form-control" placeholder="test-vm-01" required>
                </div>
            </div></div>
            <div class="card panel-card mb-3"><div class="card-header"><h2 class="h5 mb-0">Compute profile</h2></div><div class="card-body p-4 row g-3">
                <div class="col-md-3"><label class="form-label">CPU count</label><input type="number" name="cpu_count" class="form-control" min="1" max="64" value="2" required></div>
                <div class="col-md-3"><label class="form-label">Memory (MB)</label><input type="number" name="memory_mb" class="form-control" min="256" step="128" value="2048" required></div>
                <div class="col-md-3"><label class="form-label">Disk (GB)</label><input type="number" name="disk_size_gb" class="form-control" min="5" value="30" required></div>
                <div class="col-md-3"><label class="form-label">Generation</label><select name="generation" class="form-select"><option value="2">Generation 2</option><option value="1">Generation 1</option></select></div>
            </div></div>
            <div class="card panel-card mb-4"><div class="card-header"><h2 class="h5 mb-0">Network</h2></div><div class="card-body p-4 row g-3">
                <div class="col-md-6">
                    <label class="form-label">Virtual switch</label>
                    <input name="switch_name" class="form-control" value="Default Switch" required>
                    <div class="form-text">Switch names are discovered from the agent on the target page.</div>
                </div>
                <div class="col-md-6 d-flex align-items-end">
                    <div class="form-check form-switch">
                        <input type="checkbox" class="form-check-input" name="start_after_create" value="1" id="hv_start">
                        <label class="form-check-label" for="hv_start">Start VM after creation</label>
                    </div>
                </div>
            </div></div>
            <div class="d-flex justify-content-end gap-2">
                <a class="btn btn-outline-secondary" href="{{ route('virtual-machines.index') }}">Cancel</a>
                <button class="btn btn-primary"><i class="bi bi-send me-1"></i> Create VM</button>
            </div>
        </form>
    </div>
    @endif
    </div>
</div></div>
@endsection

{{-- Help modal: Azure subnet resource ID --}}
<div class="modal fade" id="helpSubnetModal" tabindex="-1" aria-labelledby="helpSubnetLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpSubnetLabel"><i class="bi bi-diagram-3 me-2"></i>Finding your Azure subnet resource ID</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="fw-semibold">What is the subnet resource ID?</p>
                <p>It's the full Azure resource identifier for the subnet where your VM will be deployed. It follows this pattern:</p>
                <pre class="bg-light p-3 rounded font-monospace small">/subscriptions/<strong>{subscription-id}</strong>/resourceGroups/<strong>{resource-group}</strong>/providers/Microsoft.Network/virtualNetworks/<strong>{vnet-name}</strong>/subnets/<strong>{subnet-name}</strong></pre>

                <hr>

                <p class="fw-semibold"><i class="bi bi-azure me-1"></i>Where to find it in the Azure Portal:</p>
                <ol class="small">
                    <li>Go to <strong>Virtual networks</strong> in the Azure Portal</li>
                    <li>Select your target virtual network</li>
                    <li>Click <strong>Subnets</strong> in the left sidebar</li>
                    <li>Click on the subnet you want to use</li>
                    <li>Copy the full <strong>Resource ID</strong> from the properties panel</li>
                </ol>

                <p class="fw-semibold mt-3">Quick links:</p>
                <div class="d-flex flex-wrap gap-2">
                    <a href="https://portal.azure.com/#browse/Microsoft.Network%2FvirtualNetworks" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Open Azure Virtual Networks
                    </a>
                    <a href="https://learn.microsoft.com/en-us/azure/virtual-network/virtual-networks-overview" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-book me-1"></i> Azure VNet docs
                    </a>
                </div>

                <div class="alert alert-info mb-0 mt-3 small">
                    <i class="bi bi-info-circle me-1"></i>
                    <strong>Note:</strong> The subnet ID is required for Azure deployments. For the simulator provider, you can leave this blank.
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>

{{-- Help modal: Image URN --}}
<div class="modal fade" id="helpImageUrnModal" tabindex="-1" aria-labelledby="helpImageUrnLabel" aria-hidden="true">
    <div class="modal-dialog modal-lg">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="helpImageUrnLabel"><i class="bi bi-disc me-2"></i>Understanding Azure image URNs</h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal" aria-label="Close"></button>
            </div>
            <div class="modal-body">
                <p class="fw-semibold">What is an image URN?</p>
                <p>An Azure image URN identifies the OS image to use for your VM. It follows this colon-delimited format:</p>
                <pre class="bg-light p-3 rounded font-monospace small"><strong>{publisher}</strong>:<strong>{offer}</strong>:<strong>{sku}</strong>:<strong>{version}</strong></pre>

                <table class="table table-sm small mt-3">
                    <thead class="table-light"><tr><th>Part</th><th>Example</th><th>Description</th></tr></thead>
                    <tbody>
                        <tr><td><strong>Publisher</strong></td><td><code>Canonical</code></td><td>The organisation that publishes the image</td></tr>
                        <tr><td><strong>Offer</strong></td><td><code>ubuntu-24_04-lts</code></td><td>The OS or software offer name</td></tr>
                        <tr><td><strong>SKU</strong></td><td><code>server</code></td><td>A specific variant of the offer</td></tr>
                        <tr><td><strong>Version</strong></td><td><code>latest</code></td><td>Use <code>latest</code> for the most recent, or a specific version number</td></tr>
                    </tbody>
                </table>

                <hr>

                <p class="fw-semibold">Common URNs:</p>
                <table class="table table-sm small">
                    <thead class="table-light"><tr><th>OS</th><th>URN</th></tr></thead>
                    <tbody>
                        <tr><td>Ubuntu 24.04 LTS</td><td><code>Canonical:ubuntu-24_04-lts:server:latest</code></td></tr>
                        <tr><td>Ubuntu 22.04 LTS</td><td><code>Canonical:0001-com-ubuntu-server-jammy:22_04-lts:latest</code></td></tr>
                        <tr><td>Debian 12</td><td><code>Debian:debian-12:12:latest</code></td></tr>
                        <tr><td>RHEL 9</td><td><code>RedHat:RHEL:9-lvm:latest</code></td></tr>
                        <tr><td>Windows Server 2022</td><td><code>MicrosoftWindowsServer:WindowsServer:2022-datacenter-azure-edition:latest</code></td></tr>
                    </tbody>
                </table>

                <p class="fw-semibold mt-3">How to list available images:</p>
                <pre class="bg-dark text-light p-3 rounded font-monospace small">az vm image list --publisher Canonical --offer ubuntu-24_04-lts --all --output table</pre>

                <div class="d-flex flex-wrap gap-2 mt-3">
                    <a href="https://portal.azure.com/#browse/Microsoft.Compute%2FVirtualMachines" target="_blank" rel="noopener" class="btn btn-outline-primary btn-sm">
                        <i class="bi bi-box-arrow-up-right me-1"></i> Open Azure VM images
                    </a>
                    <a href="https://learn.microsoft.com/en-us/azure/virtual-machines/linux/cli-ps-findimage" target="_blank" rel="noopener" class="btn btn-outline-secondary btn-sm">
                        <i class="bi bi-book me-1"></i> Find VM images docs
                    </a>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-secondary" data-bs-dismiss="modal">Close</button>
            </div>
        </div>
    </div>
</div>
@push('scripts')
<script>
    const groupSelect = document.getElementById('vm_group_id');
    const subnetSelect = document.getElementById('subnet_select');
    const subnetManual = document.getElementById('subnet_id_manual');
    const subnetToggle = document.getElementById('subnet_manual_toggle');
    const sizeSelect = document.getElementById('vm_size');
    const sizeHelp = document.getElementById('vm_size_help');
    const preflightButton = document.getElementById('run_preflight');
    const preflightResults = document.getElementById('preflight_results');

    // Return the current subnet value (from dropdown or manual field)
    const getSubnetValue = () => subnetManual.style.display === 'none' ? subnetSelect.value : subnetManual.value;

    let selectedProviderIsAzure = false;
    let selectedProvider = '{{ $blueprint?->provider ?? 'azure' }}';
    const hasBlueprint = @json((bool) $blueprint);
    const usesControlledAwsImage = @json($usesControlledAwsImage);

    const providerLabels = {
        azure: {
            sizeLabel: 'Azure VM size',
            imageLabel: 'Image URN',
            imageHelp: 'Azure URN format: Publisher:Offer:SKU:Version. Use <code>Canonical:ubuntu-24_04-lts:server:latest</code>.',
            imagePlaceholder: 'Canonical:ubuntu-24_04-lts:server:latest',
            subnetLabel: 'Azure subnet',
            subnetRequired: '(required for Azure)',
            preflightTitle: 'Azure preflight',
            preflightDesc: 'Read-only checks for placement, quota, image, network and permissions.',
            costSource: 'Retail pay-as-you-go prices from the Azure Retail Prices API.',
            osDiskMin: 30,
            osDiskMax: 4095,
        },
        aws: {
            sizeLabel: 'EC2 instance type',
            imageLabel: 'AMI ID',
            imageHelp: 'Amazon Machine Image ID. Use <code>ami-0a1212a771d1c046f</code> for Ubuntu 24.04 ARM in eu-west-2, or leave blank to auto-resolve from SSM.',
            imagePlaceholder: 'ami-0a1212a771d1c046f',
            subnetLabel: 'Subnet ID',
            subnetRequired: '(required — workload subnet auto-selected)',
            preflightTitle: 'AWS preflight',
            preflightDesc: 'Validates AMI, instance type, subnet, security group and IAM permissions.',
            costSource: 'EC2 on-demand pricing.',
            osDiskMin: 8,
            osDiskMax: 16384,
        },
        mock: {
            sizeLabel: 'Simulator size',
            imageLabel: 'Image',
            imageHelp: 'For the simulator, any descriptive name works.',
            imagePlaceholder: 'ubuntu-24.04',
            subnetLabel: 'Subnet',
            subnetRequired: '(optional for simulator)',
            preflightTitle: 'Simulator preflight',
            preflightDesc: 'Local validation only — no cloud resources checked.',
            costSource: 'No cloud cost (simulator).',
            osDiskMin: 1,
            osDiskMax: 32768,
        },
        gcp: {
            sizeLabel: 'Machine type',
            imageLabel: 'Image family',
            imageHelp: 'GCP image family from the <code>ubuntu-os-cloud</code> project, e.g. <code>ubuntu-2404-lts-amd64</code>. Or enter a full self-link.',
            imagePlaceholder: 'ubuntu-2404-lts-amd64',
            subnetLabel: 'VPC subnet name',
            subnetRequired: '(optional — uses default if blank)',
            preflightTitle: 'GCP preflight',
            preflightDesc: 'Validates GCP credentials and project access.',
            costSource: 'Google Cloud on-demand pricing estimate.',
            osDiskMin: 10,
            osDiskMax: 65536,
        },
    };
    const syncSubnetMode = () => {
        const manualMode = subnetToggle.checked;
        subnetSelect.style.display = manualMode ? 'none' : '';
        subnetManual.style.display = manualMode ? '' : 'none';
        const subnetIsRequired = (selectedProvider === 'azure' || selectedProvider === 'aws') && !manualMode && !subnetSelect.disabled;
        subnetSelect.required = subnetIsRequired;
        subnetManual.required = (selectedProvider === 'azure' || selectedProvider === 'aws') && manualMode;
    };

    // Only the visible subnet control may participate in browser validation.
    subnetToggle.addEventListener('change', syncSubnetMode);

    let sizeRequest = 0;
    const sizeLabel = (size) => {
        if (selectedProvider === 'aws') {
            const details = [size.vcpus ? `${size.vcpus} vCPU` : null, size.memory_gb ? `${size.memory_gb} GB` : null].filter(Boolean);
            return details.length ? `${size.name} · ${details.join(' · ')}` : size.name;
        }
        const details = [size.vcpus ? `${size.vcpus} vCPU` : null, size.memory_gb ? `${size.memory_gb} GB` : null].filter(Boolean);
        return details.length ? `${size.name} · ${details.join(' · ')}` : size.name;
    };
    const updatePlacement = async () => {
        selectedProviderIsAzure = groupSelect.selectedOptions[0]?.dataset.provider === 'azure';
        selectedProvider = groupSelect.selectedOptions[0]?.dataset.provider || 'azure';
        const labels = providerLabels[selectedProvider] || providerLabels.azure;

        // Update section labels (guard against missing elements)
        const setText = (id, val) => { const el = document.getElementById(id); if (el) el.textContent = val; };
        const setHtml = (id, val) => { const el = document.getElementById(id); if (el) el.innerHTML = val; };
        setText('sizeLabel', labels.sizeLabel);
        setHtml('imageLabel', usesControlledAwsImage ? 'Approved image' : labels.imageLabel);
        setHtml('image_help', usesControlledAwsImage
            ? 'Use <code>ubuntu-24.04</code>. OpenTofu selects the approved regional AMI for the instance architecture.'
            : labels.imageHelp);
        const imgField = document.getElementById('image_field');
        if (imgField) {
            imgField.placeholder = usesControlledAwsImage ? 'ubuntu-24.04' : labels.imagePlaceholder;
            // Replace the image value if it is still a recognised provider default (not user-edited)
            const knownDefaults = Object.values(providerLabels).map(l => l.imagePlaceholder);
            if (!hasBlueprint && (!imgField.value || knownDefaults.includes(imgField.value))) {
                imgField.value = labels.imagePlaceholder;
            }
        }
        setHtml('subnetLabel', labels.subnetLabel + ' <span id="subnet_requirement" class="text-secondary">' + labels.subnetRequired + '</span>');
        setText('preflightTitle', labels.preflightTitle);
        setText('preflightDesc', labels.preflightDesc);
        setText('costSource', labels.costSource);

        // Update OS disk min based on provider
        const osDiskField = document.querySelector('[name="os_disk_gb"]');
        if (osDiskField && labels.osDiskMin) {
            osDiskField.min = labels.osDiskMin;
            // Also set a reasonable max: 32768 GB (32 TB) for all providers
            osDiskField.max = labels.osDiskMax || 32768;
            if (parseInt(osDiskField.value) < labels.osDiskMin) {
                osDiskField.value = labels.osDiskMin;
            }
            const osDiskHelp = document.getElementById('os_disk_help');
            if (osDiskHelp) {
                osDiskHelp.textContent = `Minimum ${labels.osDiskMin} GB for ${selectedProvider.toUpperCase()}.`;
            }
        }

        // Populate subnets dropdown (Azure, GCP and AWS)
        if (selectedProvider === 'azure' || selectedProvider === 'gcp' || selectedProvider === 'aws') {
            subnetSelect.disabled = true;
            syncSubnetMode();
            subnetSelect.replaceChildren(new Option('Loading subnets…', ''));
            try {
                const subnetsUrl = groupSelect.selectedOptions[0].dataset.sizesUrl.replace('/vm-sizes', '/subnets');
                const resp = await fetch(subnetsUrl, {headers: {'Accept': 'application/json'}});
                const data = await resp.json();
                if (!resp.ok || data.error) {
                    throw new Error(data.error || `Subnet lookup failed (HTTP ${resp.status}).`);
                }
                const subnets = data.subnets || [];
                const emptyLabel = selectedProvider === 'gcp' ? '— Select a subnet (optional) —' : '— Select a subnet —';
                subnetSelect.replaceChildren(
                    new Option(subnets.length ? emptyLabel : 'No subnets found', ''),
                    ...subnets.map(s => new Option(`${s.vnet_name}/${s.name}${s.address_prefix ? ' · '+s.address_prefix : ''}`, s.id))
                );
                subnetSelect.disabled = false;
                if (selectedProvider === 'aws' && subnets.length) {
                    const preferred = subnets.find(s => /workload/i.test(s.name || '')) || subnets[0];
                    subnetSelect.value = preferred.id;
                }
                if (subnets.length === 0 && (selectedProvider === 'azure' || selectedProvider === 'aws')) subnetToggle.checked = true;
                syncSubnetMode();
            } catch (error) {
                subnetSelect.replaceChildren(new Option(error instanceof Error ? error.message : 'Failed to load subnets', ''));
                subnetSelect.disabled = true;
                if (selectedProvider === 'azure' || selectedProvider === 'aws') subnetToggle.checked = true;
                syncSubnetMode();
            }
        } else {
            subnetSelect.replaceChildren(new Option('N/A — no subnet required', ''));
            subnetSelect.disabled = true;
            subnetToggle.checked = false;
            syncSubnetMode();
        }

        const request = ++sizeRequest;
        const preferred = sizeSelect.value || sizeSelect.dataset.currentSize;
        sizeSelect.disabled = true;
        sizeSelect.replaceChildren(new Option('Checking availability…', ''));
        sizeHelp.textContent = 'Checking the selected account and region…';

        try {
            const response = await fetch(groupSelect.selectedOptions[0].dataset.sizesUrl, {
                headers: {'Accept': 'application/json'},
            });
            if (!response.ok) throw new Error(`Availability check returned HTTP ${response.status}`);
            const catalog = await response.json();
            if (request !== sizeRequest) return;
            sizeSelect.replaceChildren(...catalog.sizes.map((size) => new Option(sizeLabel(size), size.name)));
            if (catalog.sizes.some((size) => size.name === preferred)) sizeSelect.value = preferred;
            sizeSelect.disabled = catalog.sizes.length === 0;
            sizeHelp.textContent = catalog.sizes.length
                ? `Available in ${catalog.location}; refreshed at most hourly.`
                : `No supported sizes are currently available in ${catalog.location}.`;
        } catch (error) {
            if (request !== sizeRequest) return;
            sizeSelect.replaceChildren(new Option('Availability check failed', ''));
            sizeHelp.textContent = `${error.message}. Refresh the page to try again.`;
        }
    };
    groupSelect.addEventListener('change', updatePlacement);
    const renderPreflight = (result) => {
        preflightResults.className = '';
        preflightResults.replaceChildren(...result.checks.map((check) => {
            const row = document.createElement('div');
            row.className = 'd-flex gap-2 mb-2';
            const icon = document.createElement('i');
            const styles = {
                pass: ['bi-check-circle-fill', 'text-success'],
                fail: ['bi-x-circle-fill', 'text-danger'],
                warning: ['bi-exclamation-triangle-fill', 'text-warning'],
            }[check.status] || ['bi-question-circle', 'text-secondary'];
            icon.className = `bi ${styles[0]} ${styles[1]}`;
            const text = document.createElement('div');
            const label = document.createElement('strong');
            label.textContent = `${check.label}: `;
            text.append(label, document.createTextNode(check.message));
            row.append(icon, text);
            return row;
        }));
    };
    preflightButton.addEventListener('click', async () => {
        const btn = preflightButton;
        const originalHtml = btn.innerHTML;
        btn.disabled = true;
        btn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span> Running preflight…';
        preflightResults.textContent = `Checking ${selectedProvider.toUpperCase()} configuration…`;
        preflightResults.className = 'text-secondary';

        const form = preflightButton.closest('form');
        try {
            const response = await fetch(groupSelect.selectedOptions[0].dataset.preflightUrl, {
                method: 'POST',
                headers: {'Accept': 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': '{{ csrf_token() }}'},
                body: JSON.stringify({
                    size: sizeSelect.value,
                    image: form.elements.image.value,
                    subnet_id: getSubnetValue(),
                    public_ip: form.elements.public_ip.checked,
                    blueprint_id: @json($blueprint?->id),
                }),
            });
            if (!response.headers.get('content-type')?.includes('application/json')) {
                throw new Error(`Preflight returned an unexpected response (HTTP ${response.status}). Check your session and try again.`);
            }
            const result = await response.json();
            if (!response.ok) throw new Error(result.message || `Preflight returned HTTP ${response.status}`);
            renderPreflight(result);
        } catch (error) {
            preflightResults.textContent = error.message;
            preflightResults.className = 'text-danger';
        } finally {
            btn.disabled = false;
            btn.innerHTML = originalHtml;
        }
    });
    updatePlacement();

    // Cost estimate
    let costController = null;
    const costContainer = document.getElementById('cost_estimate');
    const refreshCostBtn = document.getElementById('refresh_cost');

    async function fetchCostEstimate() {
        const groupOption = groupSelect.selectedOptions[0];
        const costUrl = groupOption?.dataset.sizesUrl?.replace('/vm-sizes', '/cost-estimate');
        if (!costUrl) return;

        // Cancel previous request
        if (costController) costController.abort();
        costController = new AbortController();

        try {
            costContainer.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span> Fetching cost...';
            costContainer.className = 'text-secondary';

            const response = await fetch(costUrl, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content },
                body: JSON.stringify({ size: sizeSelect.value, os_disk_gb: document.querySelector('[name="os_disk_gb"]').value }),
                signal: costController.signal,
            });
            if (!response.ok) throw new Error('Cost estimate unavailable');
            const data = await response.json();

            if (data.total_monthly > 0) {
                costContainer.className = '';
                let html = `<div class="fs-4 fw-bold text-success mb-2">\$${data.total_monthly.toFixed(2)} <small class="text-secondary fs-6 fw-normal">/ month (${data.currency})</small></div>`;
                if (data.breakdown.length > 0) {
                    html += '<table class="table table-sm mb-1"><thead><tr><th>Item</th><th class="text-end">Unit</th><th class="text-end">Qty</th><th class="text-end">Subtotal</th></tr></thead><tbody>';
                    data.breakdown.forEach(b => {
                        const rowCurrency = b.currency || data.currency || '';
                        html += `<tr><td>${b.item}</td><td class="text-end small">${rowCurrency} ${b.unit_price.toFixed(4)}/${b.unit}</td><td class="text-end small">${b.quantity}</td><td class="text-end fw-semibold">${rowCurrency} ${b.subtotal.toFixed(2)}</td></tr>`;
                    });
                    html += '</tbody></table>';
                }
                if (data.disclaimer) {
                    html += `<div class="small text-secondary mt-2"><i class="bi bi-info-circle me-1"></i>${data.disclaimer}</div>`;
                }
                if (data.price_type === 'unavailable') {
                    html = '<div class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Cost estimate is currently unavailable. It will be fetched when the job completes.</div>';
                }
                costContainer.innerHTML = html;
            } else {
                costContainer.innerHTML = '<span class="text-warning"><i class="bi bi-exclamation-triangle me-1"></i>Cost estimate unavailable for this configuration.</span>';
                costContainer.className = 'text-warning';
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                costContainer.innerHTML = '<span class="text-danger">Failed to fetch cost estimate.</span>';
                costContainer.className = 'text-danger';
            }
        }
    }

    refreshCostBtn.addEventListener('click', fetchCostEstimate);
    sizeSelect.addEventListener('change', fetchCostEstimate);
    document.querySelector('[name="os_disk_gb"]').addEventListener('change', fetchCostEstimate);

    // ── Form submit with spinner ──────────────────────────────────────
    const vmForm = document.querySelector('form');
    const submitBtn = vmForm.querySelector('button[type="submit"]');
    const submitOriginalHtml = submitBtn.innerHTML;

    vmForm.addEventListener('submit', function(e) {
        // Prevent double-submission
        if (submitBtn.disabled) {
            e.preventDefault();
            return;
        }
        submitBtn.disabled = true;
        submitBtn.innerHTML = '<span class="spinner-border spinner-border-sm me-1" role="status"></span> Submitting build request…';
    });
</script>
@endpush
