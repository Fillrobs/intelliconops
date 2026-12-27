<?php

namespace App\Http\Controllers;

use App\Enums\ConnectivityMode;
use App\Models\CloudAccount;
use App\Services\CloudWorker;
use App\Services\ConnectivityProvisioner;
use App\Services\WorkerExecutionGrantService;
use App\Support\Audit;
use App\Support\TraceContext;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class CloudAccountController extends Controller
{
    public function __construct(
        private ConnectivityProvisioner $provisioner = new ConnectivityProvisioner,
    ) {}

    public function index()
    {
        $accounts = CloudAccount::withCount('groups')->orderBy('name')->get();

        return view('cloud-accounts.index', [
            'accounts' => $accounts,
            'activeTunnelAccountIds' => $this->activeTunnelAccountIds($accounts),
            'tunnelHealth' => $this->tunnelHealth($accounts),
        ]);
    }

    /**
     * Parse the worker's WireGuard status into per-account health data.
     *
     * @param  Collection  $accounts
     * @return array<int, array{healthy: bool, handshake_seconds: int|null, endpoint: string|null}>
     */
    private function tunnelHealth($accounts): array
    {
        $health = [];

        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(5)
                ->get(config('services.intelliconops_worker.url').'/v1/wireguard/status');

            if ($response->failed() || ! $response->json('success')) {
                return $health;
            }

            $out = (string) $response->json('stdout');

            // Parse each interface block
            $blocks = preg_split('/\n(?=interface:)/', $out);
            foreach ($blocks as $block) {
                if (! preg_match('/^interface:\s*(\S+)/m', $block, $ifMatch)) {
                    continue;
                }
                $iface = $ifMatch[1];

                // Extract peer public key and handshake age
                if (! preg_match('/^peer:\s*(\S+)/m', $block, $peerMatch)) {
                    continue;
                }
                $peerKey = trim($peerMatch[1]);

                $handshakeSec = null;
                if (preg_match('/latest handshake:\s*(.+)/', $block, $hsMatch)) {
                    $hs = trim($hsMatch[1]);
                    if (preg_match('/(\d+)\s*second/', $hs, $s)) {
                        $handshakeSec = (int) $s[1];
                    } elseif (preg_match('/(\d+)\s*minute/', $hs, $m)) {
                        $handshakeSec = (int) $m[1] * 60;
                    } elseif (preg_match('/(\d+)\s*hour/', $hs, $h)) {
                        $handshakeSec = (int) $h[1] * 3600;
                    }
                }

                $endpoint = null;
                if (preg_match('/^endpoint:\s*(\S+)/m', $block, $epMatch)) {
                    $endpoint = trim($epMatch[1]);
                }

                // Map interface to account by matching the peer key against
                // the host_wg_config captured during provisioning.
                foreach ($accounts as $account) {
                    $cfg = $account->connectivity_state['host_wg_config'] ?? '';
                    if (preg_match('#PublicKey\s*=\s*(\S+)#', $cfg, $km) && trim($km[1]) === $peerKey) {
                        $health[$account->id] = [
                            'healthy' => $handshakeSec !== null && $handshakeSec < 300,
                            'handshake_seconds' => $handshakeSec,
                            'endpoint' => $endpoint,
                            'iface' => $iface,
                        ];
                        break;
                    }
                }
            }
        } catch (\Throwable) {
            // Degrade gracefully — health will be empty
        }

        return $health;
    }

    /**
     * Compare the account's captured WireGuard configuration with the
     * interfaces that are actually active inside the worker. This catches the
     * common reprovisioning failure where an obsolete interface still owns the
     * cloud CIDR routes and prevents the replacement interface from starting.
     *
     * @return array<string, mixed>
     */
    private function wireGuardDiagnostics(CloudAccount $account): array
    {
        $config = (string) ($account->connectivity_state['host_wg_config'] ?? '');
        $expectedInterface = (string) ($account->connectivity_state['wg_interface'] ?? 'wg'.$account->id);
        $expectedPeer = $this->wireGuardConfigValue($config, 'PublicKey');
        $expectedEndpoint = $this->wireGuardConfigValue($config, 'Endpoint');
        $expectedAddress = $this->wireGuardConfigValue($config, 'Address');
        $expectedAllowedIps = $this->wireGuardConfigList($config, 'AllowedIPs');
        $diagnostics = [
            'available' => false,
            'expected_interface' => $expectedInterface,
            'expected_endpoint' => $expectedEndpoint,
            'expected_address' => $expectedAddress,
            'active' => false,
            'healthy' => false,
            'active_interface' => null,
            'active_endpoint' => null,
            'handshake_seconds' => null,
            'stale_interfaces' => [],
            'message' => $config === ''
                ? 'No captured WireGuard configuration is available yet.'
                : 'Worker tunnel status is unavailable.',
        ];

        if ($config === '' || $expectedPeer === null) {
            return $diagnostics;
        }

        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(5)
                ->get(config('services.intelliconops_worker.url').'/v1/wireguard/status');
            if ($response->failed() || ! $response->json('success')) {
                return $diagnostics;
            }

            $diagnostics['available'] = true;
            $blocks = preg_split('/\n(?=interface:)/', (string) $response->json('stdout')) ?: [];
            foreach ($blocks as $block) {
                if (! preg_match('/^interface:\s*(\S+)/m', $block, $interfaceMatch)) {
                    continue;
                }
                $interface = trim($interfaceMatch[1]);
                preg_match('/^peer:\s*(\S+)/m', $block, $peerMatch);
                preg_match('/^\s*endpoint:\s*(\S+)/m', $block, $endpointMatch);
                preg_match('/^\s*allowed ips:\s*(.+)$/mi', $block, $allowedMatch);
                $peer = isset($peerMatch[1]) ? trim($peerMatch[1]) : null;
                $endpoint = isset($endpointMatch[1]) ? trim($endpointMatch[1]) : null;
                $allowedIps = isset($allowedMatch[1])
                    ? array_values(array_filter(array_map('trim', explode(',', $allowedMatch[1]))))
                    : [];
                $handshakeSeconds = $this->wireGuardHandshakeSeconds($block);

                if ($peer === $expectedPeer) {
                    $diagnostics['active'] = true;
                    $diagnostics['healthy'] = $handshakeSeconds !== null && $handshakeSeconds < 300;
                    $diagnostics['active_interface'] = $interface;
                    $diagnostics['active_endpoint'] = $endpoint;
                    $diagnostics['handshake_seconds'] = $handshakeSeconds;

                    continue;
                }

                if ($expectedAllowedIps !== [] && array_intersect($expectedAllowedIps, $allowedIps) !== []) {
                    $diagnostics['stale_interfaces'][] = [
                        'interface' => $interface,
                        'endpoint' => $endpoint,
                        'allowed_ips' => $allowedIps,
                    ];
                }
            }

            $diagnostics['message'] = match (true) {
                $diagnostics['stale_interfaces'] !== [] => 'An obsolete interface owns one or more routes required by the saved tunnel.',
                ! $diagnostics['active'] => 'The saved tunnel is not active inside the worker.',
                ! $diagnostics['healthy'] => 'The tunnel is active but has no recent handshake.',
                default => 'The expected tunnel is active and has a recent handshake.',
            };
        } catch (\Throwable $exception) {
            $diagnostics['message'] = 'Worker tunnel status is unavailable: '.$exception->getMessage();
        }

        return $diagnostics;
    }

    private function wireGuardConfigValue(string $config, string $key): ?string
    {
        return preg_match('/^\s*'.preg_quote($key, '/').'\s*=\s*(.+)$/mi', $config, $match)
            ? trim($match[1])
            : null;
    }

    /** @return array<int, string> */
    private function wireGuardConfigList(string $config, string $key): array
    {
        $value = $this->wireGuardConfigValue($config, $key);

        return $value === null
            ? []
            : array_values(array_filter(array_map('trim', explode(',', $value))));
    }

    private function wireGuardHandshakeSeconds(string $block): ?int
    {
        if (! preg_match('/latest handshake:\s*(.+)/i', $block, $match)) {
            return null;
        }
        $value = trim($match[1]);
        $seconds = 0;
        $matched = false;
        foreach (['day' => 86400, 'hour' => 3600, 'minute' => 60, 'second' => 1] as $unit => $multiplier) {
            if (preg_match('/(\d+)\s*'.$unit.'s?/i', $value, $part)) {
                $seconds += (int) $part[1] * $multiplier;
                $matched = true;
            }
        }

        return $matched ? $seconds : null;
    }

    /**
     * Return the IDs of accounts whose captured WireGuard peer matches the
     * tunnel currently up inside the worker container.
     *
     * @param  Collection  $accounts
     * @return array<int, int>
     */
    private function activeTunnelAccountIds($accounts): array
    {
        $candidates = $accounts->filter(
            fn (CloudAccount $a) => in_array($a->connectivity_mode, [ConnectivityMode::DigitalOcean, ConnectivityMode::AwsVpc, ConnectivityMode::GcpVpc], true)
                && ! empty($a->connectivity_state['host_wg_config'])
        );

        if ($candidates->isEmpty()) {
            return [];
        }

        try {
            $response = Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(5)
                ->get(config('services.intelliconops_worker.url').'/v1/wireguard/status');

            if ($response->failed() || ! $response->json('success')) {
                return [];
            }

            $out = (string) $response->json('stdout');

            if (! str_contains($out, 'latest handshake:')
                || ! preg_match_all('#peer:\s*(\S+)#', $out, $allPeers)
                || empty($allPeers[1])) {
                return [];
            }
            $activePeers = array_map('trim', $allPeers[1]);
        } catch (\Throwable) {
            return [];
        }

        return $candidates
            ->filter(function (CloudAccount $a) use ($activePeers) {
                $cfg = $a->connectivity_state['host_wg_config'] ?? '';

                return preg_match('#PublicKey\s*=\s*(\S+)#', $cfg, $m)
                    && in_array(trim($m[1]), $activePeers, true);
            })
            ->pluck('id')
            ->all();
    }

    /**
     * Run the comprehensive tunnel repair script on the WSL host.
     * Requires sudo; the PHP process must be able to run it.
     */
    public function repairTunnel(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return back()->with('error', 'Repair is not available for this provider.');
        }

        $script = base_path('scripts/repair-tunnels.sh');
        if (! file_exists($script)) {
            return back()->with('error', 'Repair script not found.');
        }

        // Run repair for all tunnels (the script is idempotent).
        // Cloud CLIs need the user's HOME for auth; WireGuard needs root.
        $home = getenv('HOME');
        if (! is_string($home) || $home === '') {
            return back()->with('error', 'Tunnel repair requires HOME to be configured for the application process.');
        }
        $output = [];
        $exitCode = 0;
        exec('SUDO_USER_HOME='.escapeshellarg($home).' sudo -E bash '.escapeshellarg($script).' 2>&1', $output, $exitCode);

        $message = $exitCode === 0
            ? 'Tunnel repair completed. Check the indicators below.'
            : 'Tunnel repair finished with warnings. See output for details.';

        Audit::record('cloud_account.tunnel_repaired', $cloudAccount, null, [
            'exit_code' => $exitCode,
            'output_lines' => count($output),
        ]);

        return back()->with($exitCode === 0 ? 'success' : 'warning', $message);
    }

    /**
     * Bring the WireGuard tunnel up inside the worker from the cloud-accounts
     * index, using the host config captured during provisioning. Idempotent.
     */
    public function activateTunnel(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()
            || ! in_array($cloudAccount->connectivity_mode, [ConnectivityMode::DigitalOcean, ConnectivityMode::AwsVpc, ConnectivityMode::GcpVpc], true)) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Tunnel activation is not available for this account.');
        }

        $config = $cloudAccount->connectivity_state['host_wg_config'] ?? null;
        $iface = $cloudAccount->connectivity_state['wg_interface'] ?? 'wg0';

        if (! $config) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'No tunnel config captured yet. Complete connectivity provisioning first.');
        }

        $ctx = app(TraceContext::class);

        try {
            $response = app(WorkerExecutionGrantService::class)->post(
                Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->withHeaders($ctx->propagationHeaders())
                ->timeout(120),
                '/v1/wireguard/up',
                [
                    'config' => $config,
                    'interface' => $iface,
                ],
            );

            $result = $response->json();
            $ok = $response->successful() && ($result['success'] ?? false);

            Audit::record('cloud_account.connectivity_tunnel_connected', $cloudAccount, null, [
                'success' => $ok,
                'source' => 'index_button',
            ]);

            if ($ok) {
                return redirect()->route('cloud-accounts.index')
                    ->with('success', "WireGuard tunnel activated for {$cloudAccount->name}.");
            }

            $message = $result['stderr'] ?? $result['error'] ?? 'The worker could not bring the tunnel up.';

            return redirect()->route('cloud-accounts.index')
                ->with('error', "Tunnel activation failed: {$message}");
        } catch (\Throwable $e) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Tunnel activation error: '.$e->getMessage());
        }
    }

    public function create()
    {
        return view('cloud-accounts.create', [
            'account' => null,
        ]);
    }

    public function store(Request $request)
    {
        $data = $this->validateAccount($request);

        $account = CloudAccount::create([
            'name' => $data['name'],
            'provider' => $data['provider'],
            'tenant_id' => $data['provider'] === 'azure' ? $data['tenant_id'] : null,
            'subscription_id' => $data['provider'] === 'azure' ? $data['subscription_id'] : null,
            'client_id' => $data['provider'] === 'azure' ? $data['client_id'] : null,
            'credentials' => $this->credentialsFor($data),
            'settings' => $this->settingsFor($data),
            'enabled' => ! in_array($data['provider'], ['aws', 'gcp'], true),
            'created_by' => $request->user()->id,
        ]);
        Audit::record('cloud_account.created', $account, null, $account->makeHidden('credentials')->toArray());

        $message = match ($account->provider) {
            'aws' => 'AWS account registered. It remains disabled until the AWS provisioning adapter is available.',
            'gcp' => 'Google Cloud account registered. Verify credentials and enable the account before assigning VM groups.',
            default => 'Cloud account saved.',
        };

        return redirect()->route('cloud-accounts.index')->with('success', $message);
    }

    public function edit(CloudAccount $cloudAccount)
    {
        return view('cloud-accounts.create', [
            'account' => $cloudAccount->load(['groups' => fn ($query) => $query->orderBy('name')]),
        ]);
    }

    public function update(Request $request, CloudAccount $cloudAccount)
    {
        $data = $this->validateAccount($request, $cloudAccount);

        $before = $cloudAccount->makeHidden('credentials')->toArray();
        $credentials = $this->credentialsFor($data, $cloudAccount);

        $cloudAccount->update([
            'name' => $data['name'],
            'provider' => $data['provider'],
            'tenant_id' => $data['provider'] === 'azure' ? $data['tenant_id'] : null,
            'subscription_id' => $data['provider'] === 'azure' ? $data['subscription_id'] : null,
            'client_id' => $data['provider'] === 'azure' ? $data['client_id'] : null,
            'credentials' => $credentials,
            'settings' => $this->settingsFor($data, $cloudAccount),
            'enabled' => $data['provider'] === 'aws'
                ? ($this->provisioner->isProvisioned($cloudAccount) && $request->boolean('enabled'))
                : $request->boolean('enabled'),
        ]);
        Audit::record('cloud_account.updated', $cloudAccount, $before, $cloudAccount->fresh()->makeHidden('credentials')->toArray());

        $message = $cloudAccount->provider === 'aws' && ! $cloudAccount->enabled
            ? 'AWS account updated. Enable it once connectivity is provisioned.'
            : 'Cloud account updated.';

        return redirect()->route('cloud-accounts.index')->with('success', $message);
    }

    /**
     * Verify cloud account credentials are valid.
     */
    public function verify(Request $request, CloudAccount $cloudAccount)
    {
        try {
            $result = app(CloudWorker::class)->verifyCredentials($cloudAccount);
        } catch (\Throwable $e) {
            $result = [
                'ok' => false,
                'provider' => $cloudAccount->provider,
                'message' => $e->getMessage(),
                'details' => [],
            ];
        }

        if ($request->wantsJson()) {
            return response()->json($result);
        }

        if ($result['ok']) {
            return redirect()->back()->with('success', $result['message']);
        }

        return redirect()->back()->with('error', 'Credential verification failed: '.$result['message']);
    }

    /** @return array<string, mixed> */
    private function validateAccount(Request $request, ?CloudAccount $account = null): array
    {
        $this->normalizeAwsInput($request);
        $this->normalizeGcpInput($request);

        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'],
            'provider' => ['required', Rule::in(['azure', 'aws', 'gcp', 'mock'])],
            'tenant_id' => ['nullable', 'string', 'max:100'],
            'subscription_id' => ['nullable', 'string', 'max:100'],
            'client_id' => ['nullable', 'string', 'max:100'],
            'client_secret' => ['nullable', 'string', 'max:500'],
            'default_vnet_resource_group' => ['nullable', 'string', 'max:100'],
            'aws_account_id' => ['nullable', 'digits:12'],
            'aws_default_region' => ['nullable', 'string', 'max:32', 'regex:/^[a-z]{2}(?:-[a-z0-9]+)+-\d$/'],
            'aws_workload_security_group_id' => ['nullable', 'string', 'regex:/^sg-[a-f0-9]{8,17}$/'],
            'aws_role_arn' => ['nullable', 'string', 'max:2048', 'regex:/^arn:aws(?:-[a-z0-9-]+)?:iam::\d{12}:role\/[A-Za-z0-9+=,.@_\/-]+$/'],
            'aws_trust_anchor_arn' => ['nullable', 'string', 'max:2048', 'regex:/^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z]{2}(?:-[a-z0-9]+)+-\d:\d{12}:trust-anchor\/[A-Za-z0-9-]+$/'],
            'aws_profile_arn' => ['nullable', 'string', 'max:2048', 'regex:/^arn:aws(?:-[a-z0-9-]+)?:rolesanywhere:[a-z]{2}(?:-[a-z0-9]+)+-\d:\d{12}:profile\/[A-Za-z0-9-]+$/'],
            'gcp_project_id' => ['nullable', 'string', 'max:100', 'regex:/^[a-z][a-z0-9-]{4,28}[a-z0-9]$/'],
            'gcp_service_account_email' => ['nullable', 'string', 'max:255', 'email'],
            'gcp_default_region' => ['nullable', 'string', 'max:50'],
            'gcp_disk_encryption_key' => ['nullable', 'string', 'max:255', 'regex:/^projects\/[a-z][a-z0-9-]{4,28}[a-z0-9]\/locations\/[a-z0-9-]+\/keyRings\/[A-Za-z0-9_-]{1,63}\/cryptoKeys\/[A-Za-z0-9_-]{1,63}$/'],
            'gcp_service_account_key' => ['nullable', 'string', 'max:16000'],
            'enabled' => ['nullable', 'boolean'],
        ]);

        if ($data['provider'] === 'azure') {
            $request->validate([
                'tenant_id' => ['required'],
                'subscription_id' => ['required'],
                'client_id' => ['required'],
            ]);
        }

        if ($data['provider'] === 'aws') {
            $request->validate([
                'aws_account_id' => ['required', 'digits:12'],
                'aws_default_region' => ['required'],
                'aws_role_arn' => ['required'],
                'aws_trust_anchor_arn' => ['required'],
                'aws_profile_arn' => ['required'],
            ]);

            foreach (['aws_role_arn', 'aws_trust_anchor_arn', 'aws_profile_arn'] as $arnField) {
                if (! str_contains($data[$arnField], ':'.$data['aws_account_id'].':')) {
                    throw ValidationException::withMessages([
                        $arnField => 'This ARN must belong to the AWS account ID entered above.',
                    ]);
                }
            }

            foreach (['aws_trust_anchor_arn', 'aws_profile_arn'] as $arnField) {
                if (! str_contains($data[$arnField], ':'.$data['aws_default_region'].':')) {
                    throw ValidationException::withMessages([
                        $arnField => 'This Roles Anywhere ARN must use the default AWS region entered above.',
                    ]);
                }
            }
        }

        if ($data['provider'] === 'gcp') {
            $request->validate([
                'gcp_project_id' => ['required'],
                'gcp_service_account_email' => ['required', 'email'],
                'gcp_default_region' => ['required'],
                'gcp_disk_encryption_key' => ['required'],
            ]);
        }

        return $data;
    }

    private function normalizeAwsInput(Request $request): void
    {
        $accountId = $request->input('aws_account_id');
        $region = $request->input('aws_default_region');
        $roleArn = $request->input('aws_role_arn');
        $trustAnchorArn = $request->input('aws_trust_anchor_arn');
        $profileArn = $request->input('aws_profile_arn');
        $workloadSecurityGroupId = $request->input('aws_workload_security_group_id');

        $request->merge([
            'aws_account_id' => is_string($accountId) ? trim($accountId) : $accountId,
            'aws_default_region' => is_string($region) ? strtolower(trim($region)) : $region,
            'aws_role_arn' => is_string($roleArn) ? trim($roleArn, " \t\n\r\0\x0B\"'`") : $roleArn,
            'aws_trust_anchor_arn' => is_string($trustAnchorArn) ? trim($trustAnchorArn, " \t\n\r\0\x0B\"'`") : $trustAnchorArn,
            'aws_profile_arn' => is_string($profileArn) ? trim($profileArn, " \t\n\r\0\x0B\"'`") : $profileArn,
            'aws_workload_security_group_id' => is_string($workloadSecurityGroupId) ? strtolower(trim($workloadSecurityGroupId)) : $workloadSecurityGroupId,
        ]);
    }

    private function normalizeGcpInput(Request $request): void
    {
        $projectId = $request->input('gcp_project_id');
        $region = $request->input('gcp_default_region');
        $email = $request->input('gcp_service_account_email');
        $diskEncryptionKey = $request->input('gcp_disk_encryption_key');

        $request->merge([
            'gcp_project_id' => is_string($projectId) ? strtolower(trim($projectId)) : $projectId,
            'gcp_default_region' => is_string($region) ? strtolower(trim($region)) : $region,
            'gcp_service_account_email' => is_string($email) ? strtolower(trim($email)) : $email,
            'gcp_disk_encryption_key' => is_string($diskEncryptionKey) ? trim($diskEncryptionKey) : $diskEncryptionKey,
        ]);
    }

    /** @param array<string, mixed> $data */
    private function credentialsFor(array $data, ?CloudAccount $account = null): ?array
    {
        if ($data['provider'] === 'azure') {
            if (filled($data['client_secret'] ?? null)) {
                return ['client_secret' => $data['client_secret']];
            }

            return $account?->provider === 'azure' ? $account->credentials : null;
        }

        if ($data['provider'] === 'gcp') {
            if (filled($data['gcp_service_account_key'] ?? null)) {
                return ['gcp_service_account_key' => $data['gcp_service_account_key']];
            }

            return $account?->provider === 'gcp' ? $account->credentials : null;
        }

        if ($data['provider'] === 'aws') {
            return null;
        }

        return null;
    }

    /** @param array<string, mixed> $data */
    private function settingsFor(array $data, ?CloudAccount $account = null): array
    {
        $providerSettings = match ($data['provider']) {
            'azure' => ['default_vnet_resource_group' => $data['default_vnet_resource_group'] ?? null],
            'aws' => [
                'aws_account_id' => $data['aws_account_id'],
                'aws_default_region' => $data['aws_default_region'],
                'aws_role_arn' => $data['aws_role_arn'],
                'aws_trust_anchor_arn' => $data['aws_trust_anchor_arn'],
                'aws_profile_arn' => $data['aws_profile_arn'],
                'aws_workload_security_group_id' => $data['aws_workload_security_group_id'] ?? null,
                'authentication' => 'roles_anywhere',
                'adapter_status' => 'planned',
            ],
            'gcp' => [
                'gcp_project_id' => $data['gcp_project_id'],
                'gcp_service_account_email' => $data['gcp_service_account_email'],
                'gcp_default_region' => $data['gcp_default_region'],
                'gcp_disk_encryption_key' => $data['gcp_disk_encryption_key'],
            ],
            default => [],
        };

        return $account?->provider === $data['provider']
            ? array_replace($account->settings ?? [], $providerSettings)
            : $providerSettings;
    }

    // ─── Connectivity ───────────────────────────────────────────────

    public function connectivity(CloudAccount $cloudAccount, string $provider)
    {
        // Validate the URL provider matches the account
        if ($cloudAccount->provider !== $provider) {
            return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider]);
        }

        if (! $cloudAccount->supportsConnectivity()) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Connectivity configuration is only available for Azure, AWS, and GCP cloud accounts.');
        }

        try {
            $automationSshKey = app(CloudWorker::class)->automationSshKeyStatus();
        } catch (\Throwable $exception) {
            $automationSshKey = [
                'configured' => false,
                'fingerprint' => null,
                'message' => 'Automation worker key status is unavailable: '.$exception->getMessage(),
            ];
        }

        $modes = match ($cloudAccount->provider) {
            'aws' => [ConnectivityMode::None, ConnectivityMode::AwsVpc],
            'gcp' => [ConnectivityMode::None, ConnectivityMode::GcpVpc],
            default => [ConnectivityMode::None, ConnectivityMode::DigitalOcean],
        };

        return view('cloud-accounts.connectivity', [
            'account' => $cloudAccount,
            'modes' => $modes,
            'plan' => $cloudAccount->connectivity_mode !== ConnectivityMode::None
                ? $this->provisioner->generatePlan($cloudAccount)
                : null,
            'teardownPlan' => $this->provisioner->isProvisioned($cloudAccount)
                ? $this->provisioner->generateTeardownPlan($cloudAccount)
                : null,
            'status' => $this->provisioner->status($cloudAccount),
            'isProvisioned' => $this->provisioner->isProvisioned($cloudAccount),
            'automationSshKey' => $automationSshKey,
            'tunnelDiagnostics' => $this->wireGuardDiagnostics($cloudAccount),
        ]);
    }

    public function recoverTunnel(CloudAccount $cloudAccount)
    {
        if (! in_array($cloudAccount->connectivity_mode, [ConnectivityMode::DigitalOcean, ConnectivityMode::AwsVpc, ConnectivityMode::GcpVpc], true)) {
            return back()->with('error', 'Tunnel recovery is not available for this connectivity mode.');
        }

        $config = (string) ($cloudAccount->connectivity_state['host_wg_config'] ?? '');
        $interface = (string) ($cloudAccount->connectivity_state['wg_interface'] ?? 'wg'.$cloudAccount->id);
        if ($config === '') {
            return back()->with('error', 'No captured tunnel configuration is available to recover.');
        }

        $diagnostics = $this->wireGuardDiagnostics($cloudAccount);
        $retired = [];
        try {
            foreach ($diagnostics['stale_interfaces'] ?? [] as $stale) {
                $staleInterface = (string) ($stale['interface'] ?? '');
                if ($staleInterface === '' || $staleInterface === $interface
                    || preg_match('/^[a-zA-Z0-9_-]{1,15}$/', $staleInterface) !== 1) {
                    continue;
                }
                $down = app(WorkerExecutionGrantService::class)->post(
                    Http::withToken(config('services.intelliconops_worker.token'))
                    ->acceptJson()
                    ->timeout(60)
                    ->withQueryParameters(['interface' => $staleInterface, 'remove_config' => 'true']),
                    '/v1/wireguard/down',
                    [],
                );
                if ($down->failed() || ! $down->json('success')) {
                    throw new \RuntimeException($down->json('error') ?: $down->json('stderr') ?: "Could not retire {$staleInterface}.");
                }
                $retired[] = $staleInterface;
            }

            $up = app(WorkerExecutionGrantService::class)->post(
                Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->timeout(60),
                '/v1/wireguard/up',
                [
                    'config' => $config,
                    'interface' => $interface,
                ],
            );
            if ($up->failed() || ! $up->json('success')) {
                throw new \RuntimeException($up->json('error') ?: $up->json('stderr') ?: "Could not activate {$interface}.");
            }
        } catch (\Throwable $exception) {
            return back()->with('error', 'Tunnel recovery failed: '.$exception->getMessage());
        }

        Audit::record('cloud_account.connectivity_tunnel_recovered', $cloudAccount, null, [
            'activated_interface' => $interface,
            'retired_interfaces' => $retired,
        ]);

        $message = $retired === []
            ? "Tunnel {$interface} activated. Run the verification steps to confirm its handshake."
            : 'Retired '.implode(', ', $retired)." and activated {$interface}. Run the verification steps to confirm its handshake.";

        return back()->with('success', $message);
    }

    public function provisionAutomationSshKey(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Automation SSH keys are only available for Azure, AWS, and GCP cloud accounts.');
        }

        try {
            $status = app(CloudWorker::class)->provisionAutomationSshKey();
        } catch (\Throwable $exception) {
            return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
                ->with('error', 'Could not provision the automation SSH key: '.$exception->getMessage());
        }

        Audit::record('cloud_account.automation_ssh_key_provisioned', $cloudAccount, null, [
            'fingerprint' => $status['fingerprint'],
        ]);

        return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
            ->with('success', 'Automation SSH key is ready for new VMs.');
    }

    public function updateConnectivity(Request $request, CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Connectivity configuration is only available for Azure, AWS, and GCP cloud accounts.');
        }

        $data = $request->validate([
            'connectivity_mode' => ['required', Rule::in(array_column(ConnectivityMode::cases(), 'value'))],
        ]);

        $mode = ConnectivityMode::from($data['connectivity_mode']);

        // Validate and collect mode-specific config fields
        $config = [];
        foreach ($mode->configFields() as $key => $field) {
            $value = $request->input("config.{$key}");
            if ($field['required'] && empty($value) && $mode !== ConnectivityMode::None) {
                // Skip validation if switching to None
                continue;
            }
            if (filled($value)) {
                $config[$key] = $value;
            }
        }

        // Also capture common fields
        foreach (['vnet_resource_group', 'vnet_name', 'vnet_address_space', 'workload_subnet_prefix', 'location', 'nsg_name', 'nat_gateway_name', 'nat_public_ip_name', 'aws_region', 'vpc_cidr', 'public_subnet_cidr', 'private_subnet_cidr', 'key_name', 'host_public_ip', 'gcp_region', 'gcp_subnet_cidr', 'gcp_network_name', 'gcp_subnet_name', 'gcp_router_machine_type', 'fw_rule_name'] as $field) {
            $value = $request->input("config.{$field}");
            if (filled($value)) {
                $config[$field] = $value;
            }
        }

        $cloudAccount->setConnectivityMode($mode->value);
        $cloudAccount->setConnectivityConfig($config);

        // Clear provisioning state when mode changes
        if ($cloudAccount->connectivity_state !== []) {
            $cloudAccount->setConnectivityState([]);
        }

        $cloudAccount->save();
        Audit::record('cloud_account.connectivity_updated', $cloudAccount, null, [
            'mode' => $mode->value,
            'config' => $config,
        ]);

        return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
            ->with('success', 'Connectivity configuration saved.');
    }

    public function provisionConnectivity(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Connectivity configuration is only available for Azure and AWS cloud accounts.');
        }

        if ($cloudAccount->connectivity_mode === ConnectivityMode::None) {
            return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
                ->with('error', 'Select a connectivity mode before provisioning.');
        }

        $validation = $this->provisioner->validate($cloudAccount);

        if (! $validation['valid']) {
            return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
                ->with('error', 'Cannot provision: '.implode(' ', $validation['errors']));
        }

        // Mark as provisioned with a timestamp — actual Azure provisioning
        // may be done via CLI or a future automation workflow. Merge into the
        // existing state so captured values (e.g. host_wg_config) are preserved.
        $cloudAccount->setConnectivityState(array_merge($cloudAccount->connectivity_state, [
            'provisioned' => true,
            'provisioned_at' => now()->toIso8601String(),
            'provisioned_by' => request()->user()->id,
            'mode' => $cloudAccount->connectivity_mode->value,
            'plan_generated' => true,
        ]));
        $cloudAccount->save();

        Audit::record('cloud_account.connectivity_provisioned', $cloudAccount, null, [
            'mode' => $cloudAccount->connectivity_mode->value,
        ]);

        return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
            ->with('success', 'Connectivity plan marked as provisioned. Follow the provisioning steps below to create the resources.');
    }

    public function connectivityStatus(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return response()->json(['error' => 'Not available for this provider.'], 422);
        }

        return response()->json($this->provisioner->status($cloudAccount));
    }

    public function teardownConnectivity(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return redirect()->route('cloud-accounts.index')
                ->with('error', 'Teardown is only available for Azure and AWS cloud accounts.');
        }

        if ($cloudAccount->connectivity_mode === ConnectivityMode::AwsVpc) {
            return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
                ->with('error', 'Connectivity state was not reset. Use the guarded aws-demo-router.sh destroy command so state is cleared only after cloud teardown succeeds.');
        }

        $cloudAccount->setConnectivityState([]);
        $cloudAccount->save();

        Audit::record('cloud_account.connectivity_torndown', $cloudAccount, null, [
            'mode' => $cloudAccount->connectivity_mode->value,
        ]);

        return redirect()->route('cloud-accounts.connectivity', [$cloudAccount, $cloudAccount->provider])
            ->with('success', 'Connectivity state reset. Run the teardown commands below to destroy the resources.');
    }

    // ─── Workload NAT toggle ──────────────────────────────────────────

    public function toggleWorkloadNat(Request $request, CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return response()->json(['error' => 'Not available for this provider.'], 422);
        }

        $state = $cloudAccount->connectivity_state;
        if (! ($state['provisioned'] ?? false)) {
            return response()->json(['error' => 'Connectivity is not provisioned yet.'], 422);
        }

        $request->validate(['enabled' => ['required', 'boolean']]);
        $enable = $request->boolean('enabled');

        $config = $cloudAccount->connectivity_config;

        // Build the params the worker needs to reach and configure the router
        $params = match ($cloudAccount->provider) {
            'azure' => [
                'router_tunnel_ip' => $this->azureRouterTunnelIp($config),
                'router_ssh_user' => 'intelliconops',
                'workload_subnet' => $config['workload_subnet_prefix'] ?? '10.0.0.0/24',
                'cloud_config' => [
                    'vnet_resource_group' => $config['vnet_resource_group'] ?? 'NetworkWatcherRG',
                    'vnet_name' => $config['vnet_name'] ?? 'intelliconops-network1',
                    'route_table_name' => $config['route_table_name'] ?? 'intelliconops-workload-rt',
                    'router_private_ip' => $config['azure_router_private_ip'] ?? '10.0.0.100',
                    'location' => $config['location'] ?? 'uksouth',
                ],
            ],
            'aws' => [
                'router_tunnel_ip' => $this->awsRouterTunnelIp($config),
                'router_ssh_user' => 'ubuntu',
                'ssh_key_path' => '/workspace/aws/intelliconops-key.pem',
                'workload_subnet' => $config['private_subnet_cidr'] ?? '10.1.1.0/24',
                'cloud_config' => [
                    'aws_region' => $config['aws_region'] ?? 'eu-west-2',
                    'aws_vpc_id' => $config['aws_vpc_id'] ?? '',
                    'router_instance_name' => $config['router_instance_name'] ?? 'intelliconops-wg-router',
                    'router_security_group_name' => $config['sg_name'] ?? 'intelliconops-wg-sg',
                ],
            ],
            'gcp' => [
                'router_tunnel_ip' => $this->gcpRouterTunnelIp($config),
                'router_ssh_user' => 'intelliconops',
                'workload_subnet' => $config['gcp_subnet_cidr'] ?? '10.154.0.0/20',
                'cloud_config' => [
                    'gcp_region' => $config['gcp_region'] ?? 'europe-west2',
                    'router_vm_name' => $config['router_vm_name'] ?? 'intelliconops-wg-router',
                ],
            ],
            default => [],
        };

        if (empty($params['router_tunnel_ip'])) {
            return response()->json(['error' => 'Could not determine router tunnel IP. Ensure connectivity is fully provisioned.'], 422);
        }

        $result = app(CloudWorker::class)->toggleWorkloadNat($cloudAccount, $enable, $params);

        if ($result['success'] ?? false) {
            // Persist the setting
            $cfg = $cloudAccount->connectivity_config;
            $cfg['workload_nat_enabled'] = $enable;
            $cloudAccount->setConnectivityConfig($cfg);
            $cloudAccount->save();

            Audit::record(
                $enable ? 'cloud_account.workload_nat_enabled' : 'cloud_account.workload_nat_disabled',
                $cloudAccount, null,
                ['provider' => $cloudAccount->provider, 'workload_subnet' => $params['workload_subnet']],
            );
        }

        return response()->json($result);
    }

    public function workloadNatStatus(CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return response()->json(['error' => 'Not available for this provider.'], 422);
        }

        $config = $cloudAccount->connectivity_config;
        $params = match ($cloudAccount->provider) {
            'azure' => [
                'router_tunnel_ip' => $this->azureRouterTunnelIp($config),
                'workload_subnet' => $config['workload_subnet_prefix'] ?? '10.0.0.0/24',
                'ssh_user' => 'intelliconops',
            ],
            'aws' => [
                'router_tunnel_ip' => $this->awsRouterTunnelIp($config),
                'workload_subnet' => $config['private_subnet_cidr'] ?? '10.1.1.0/24',
                'ssh_user' => 'ubuntu',
                'ssh_key_path' => '/workspace/aws/intelliconops-key.pem',
            ],
            'gcp' => [
                'router_tunnel_ip' => $this->gcpRouterTunnelIp($config),
                'workload_subnet' => $config['gcp_subnet_cidr'] ?? '10.154.0.0/20',
                'ssh_user' => 'intelliconops',
            ],
            default => [],
        };

        if (empty($params['router_tunnel_ip'])) {
            return response()->json(['success' => false, 'enabled' => false, 'message' => 'Router tunnel IP not available.', 'details' => []]);
        }

        // Check local config first for instant response
        $localEnabled = $config['workload_nat_enabled'] ?? false;

        $result = app(CloudWorker::class)->workloadNatStatus(
            $params['router_tunnel_ip'],
            $params['workload_subnet'],
            $params['ssh_user'],
            $params['ssh_key_path'] ?? null,
        );

        // If the worker says it's enabled but local config doesn't match, sync it
        if (($result['enabled'] ?? null) !== null && $result['enabled'] !== $localEnabled) {
            $cfg = $cloudAccount->connectivity_config;
            $cfg['workload_nat_enabled'] = $result['enabled'];
            $cloudAccount->setConnectivityConfig($cfg);
            $cloudAccount->save();
        }

        return response()->json($result);
    }

    private function azureRouterTunnelIp(array $config): string
    {
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.0.0/24';
        $prefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');

        return "{$prefix}.2";  // Router gets .2, host gets .1
    }

    private function awsRouterTunnelIp(array $config): string
    {
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.1.0/24';
        $prefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');

        return "{$prefix}.2";
    }

    private function gcpRouterTunnelIp(array $config): string
    {
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.2.0/24';
        $prefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');

        return "{$prefix}.2";
    }

    public function executeProvisionCommand(Request $request, CloudAccount $cloudAccount)
    {
        if (! $cloudAccount->supportsConnectivity()) {
            return response()->json(['error' => 'Not available for this provider.'], 422);
        }

        $request->validate([
            'command' => ['nullable', 'string', 'max:20000'],
            'step' => ['required', 'integer'],
        ]);

        $validation = $this->provisioner->validate($cloudAccount);
        if (! $validation['valid']) {
            return response()->json([
                'error' => 'Connectivity configuration is invalid: '.implode(' ', $validation['errors']),
            ], 422);
        }

        // Verify the command matches one from the current plan
        $plan = $this->provisioner->generatePlan($cloudAccount);
        $requestedStep = (int) $request->input('step');

        $matched = false;
        $executableCommands = array_merge(
            $plan['commands'] ?? [],
            $plan['verify_commands'] ?? [],
        );

        foreach ($executableCommands as $cmd) {
            if ($cmd['step'] == $requestedStep) {
                // Use the freshly-generated command instead of the client-supplied one.
                // This prevents mismatches from dynamic script generation or page caching.
                $request->merge(['command' => $cmd['command']]);
                $matched = true;
                break;
            }
        }

        if (! $matched) {
            return response()->json([
                'error' => 'Command does not match the current provisioning plan.',
            ], 403);
        }

        // Proxy execution to the python-worker, which has the CLI installed.
        $ctx = app(TraceContext::class);

        // Step 13 (Azure) and Step 8 (GCP) WireGuard auto-activation:
        // instead of running a shell command, push the config captured in the
        // previous step into the worker and bring the tunnel up inside the
        // container — no manual host setup required.
        $autoActivateSteps = [
            ConnectivityMode::DigitalOcean->value => 13,
            ConnectivityMode::GcpVpc->value => 8,
        ];
        if (isset($autoActivateSteps[$cloudAccount->connectivity_mode->value])
            && $requestedStep === $autoActivateSteps[$cloudAccount->connectivity_mode->value]) {
            return $this->connectWorkerTunnel($cloudAccount, $ctx);
        }

        try {
            $payload = [
                'command' => $request->input('command'),
                'provider' => $cloudAccount->provider,
                'timeout_seconds' => 3600,
            ];

            if ($cloudAccount->provider === 'azure') {
                $payload['subscription_id'] = $cloudAccount->subscription_id;
                $payload['tenant_id'] = $cloudAccount->tenant_id;
                $payload['client_id'] = $cloudAccount->client_id;
                $payload['client_secret'] = $cloudAccount->credentials['client_secret'] ?? null;
            }

            if ($cloudAccount->provider === 'aws') {
                $payload['aws_role_arn'] = $cloudAccount->settings['aws_role_arn'] ?? null;
                $payload['aws_trust_anchor_arn'] = $cloudAccount->settings['aws_trust_anchor_arn'] ?? null;
                $payload['aws_profile_arn'] = $cloudAccount->settings['aws_profile_arn'] ?? null;
            }

            if ($cloudAccount->provider === 'gcp') {
                $payload['gcp_project_id'] = $cloudAccount->settings['gcp_project_id'] ?? null;
                $payload['gcp_service_account_key'] = $cloudAccount->credentials['gcp_service_account_key'] ?? null;
            }

            $response = app(WorkerExecutionGrantService::class)->post(
                Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->withHeaders($ctx->propagationHeaders())
                ->timeout(3700),
                '/v1/cli/execute',
                $payload,
            );

            if ($response->failed()) {
                $detail = $response->json('detail');
                $message = is_array($detail) ? ($detail['message'] ?? json_encode($detail)) : ($detail ?? "HTTP {$response->status()}");

                return response()->json([
                    'success' => false,
                    'exit_code' => -1,
                    'stdout' => '',
                    'stderr' => $message,
                    'error' => "Worker returned HTTP {$response->status()}.",
                ]);
            }

            $result = $response->json();

            // Capture the quota-safe VM size chosen by Step 9 so Step 10 (which
            // regenerates the plan) creates a router VM that will actually deploy.
            if ($requestedStep === 9
                && ($result['success'] ?? false)
                && $cloudAccount->connectivity_mode === ConnectivityMode::DigitalOcean
                && preg_match('/RECOMMENDED_SIZE=(\S+)/', (string) ($result['stdout'] ?? ''), $sizeMatch)
            ) {
                $config = $cloudAccount->connectivity_config;
                $config['azure_router_vm_size'] = $sizeMatch[1];
                $cloudAccount->setConnectivityConfig($config);
                $cloudAccount->save();
            }

            // Capture the AWS VPC ID from Step 1 so subsequent steps use the
            // exact VPC — avoids tag collisions with stale VPCs.
            if ($requestedStep === 1
                && ($result['success'] ?? false)
                && $cloudAccount->connectivity_mode === ConnectivityMode::AwsVpc
                && preg_match('/VPC_ID:(vpc-[a-f0-9]+)/', (string) ($result['stdout'] ?? ''), $m)
            ) {
                $config = $cloudAccount->connectivity_config;
                $config['aws_vpc_id'] = $m[1];
                $cloudAccount->setConnectivityConfig($config);
                $cloudAccount->save();
            }

            // Capture the WireGuard host config emitted by Step 12 (Azure),
            // Step 18 (AWS), or Step 7 (GCP), wrapped in markers, so the
            // tunnel can be auto-started on worker boot and re-activated via
            // a single click.
            $hostConfigSteps = [7, 12, 18];
            if (in_array($requestedStep, $hostConfigSteps, true)
                && ($result['success'] ?? false)
                && $cloudAccount->connectivity_mode !== ConnectivityMode::None
                && preg_match('/__WGHOST_BEGIN__\s*(.+?)\s*__WGHOST_END__/s', (string) ($result['stdout'] ?? ''), $matches)
            ) {
                $state = $cloudAccount->connectivity_state;
                $state['host_wg_config'] = trim($matches[1]);
                $state['wg_interface'] = 'wg'.$cloudAccount->id;
                $cloudAccount->setConnectivityState($state);
                $cloudAccount->save();

                // Also push the config to the worker now so it starts immediately
                // and writes /etc/wireguard/wg{id}.conf for auto-start on next boot.
                try {
                    $activation = app(WorkerExecutionGrantService::class)->post(
                        Http::withToken(config('services.intelliconops_worker.token'))
                        ->acceptJson()
                        ->timeout(60),
                        '/v1/wireguard/up',
                        [
                            'config' => trim($matches[1]),
                            'interface' => 'wg'.$cloudAccount->id,
                        ],
                    );
                    if ($activation->failed() || ! $activation->json('success')) {
                        $activationMessage = $activation->json('error')
                            ?: $activation->json('stderr')
                            ?: "Worker returned HTTP {$activation->status()}.";
                        $result = [
                            ...$result,
                            'success' => false,
                            'exit_code' => $activation->json('exit_code') ?? -1,
                            'stderr' => $activationMessage,
                            'error' => 'WireGuard configuration was captured, but automatic activation failed. Open Tunnel health to retire conflicting interfaces and retry.',
                        ];
                    }
                } catch (\Throwable $exception) {
                    $result = [
                        ...$result,
                        'success' => false,
                        'exit_code' => -1,
                        'stderr' => $exception->getMessage(),
                        'error' => 'WireGuard configuration was captured, but automatic activation could not be completed.',
                    ];
                }
            }

            Audit::record('cloud_account.connectivity_command_executed', $cloudAccount, null, [
                'step' => $requestedStep,
                'command' => $request->input('command'),
                'exit_code' => $result['exit_code'] ?? null,
                'success' => $result['success'] ?? false,
            ]);

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Bring the WireGuard tunnel up inside the python-worker using the host
     * config captured during Step 12. This makes the worker reach cloud
     * workload VMs on their private IPs with no manual host configuration.
     */
    private function connectWorkerTunnel(CloudAccount $cloudAccount, TraceContext $ctx)
    {
        $config = $cloudAccount->connectivity_state['host_wg_config'] ?? null;
        $iface = $cloudAccount->connectivity_state['wg_interface'] ?? 'wg0';

        if (! $config) {
            return response()->json([
                'success' => false,
                'exit_code' => -1,
                'stdout' => '',
                'stderr' => '',
                'error' => 'No tunnel config captured yet. Run Step 12 first — it generates and stores the host config automatically.',
            ]);
        }

        try {
            $response = app(WorkerExecutionGrantService::class)->post(
                Http::withToken(config('services.intelliconops_worker.token'))
                ->acceptJson()
                ->withHeaders($ctx->propagationHeaders())
                ->timeout(120),
                '/v1/wireguard/up',
                [
                    'config' => $config,
                    'interface' => $iface,
                ],
            );

            if ($response->failed()) {
                $detail = $response->json('detail');
                $message = is_array($detail) ? ($detail['message'] ?? json_encode($detail)) : ($detail ?? "HTTP {$response->status()}");

                return response()->json([
                    'success' => false,
                    'exit_code' => -1,
                    'stdout' => '',
                    'stderr' => $message,
                    'error' => "Worker returned HTTP {$response->status()}.",
                ]);
            }

            $result = $response->json();

            Audit::record('cloud_account.connectivity_tunnel_connected', $cloudAccount, null, [
                'success' => $result['success'] ?? false,
                'exit_code' => $result['exit_code'] ?? null,
            ]);

            return response()->json($result);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }
}
