<?php

namespace App\Services;

use App\Enums\ConnectivityMode;
use App\Models\CloudAccount;

class ConnectivityProvisioner
{
    /**
     * Generate the provisioning plan for a cloud account's connectivity mode.
     *
     * @return array{commands: array<int, array{step: int, label: string, command: string, description: string}>, manual_steps: array<int, array{step: int, label: string, description: string}>, warnings: string[]}
     */
    public function generatePlan(CloudAccount $account): array
    {
        $mode = $account->connectivity_mode;

        $plan = match ($mode) {
            ConnectivityMode::None => $this->nonePlan(),
            ConnectivityMode::DigitalOcean => $this->digitalOceanPlan($account),
            ConnectivityMode::AwsVpc => $this->awsVpcPlan($account),
            ConnectivityMode::GcpVpc => $this->gcpVpcPlan($account),
            default => $this->nonePlan(),
        };

        // Attach field-step dependency matrix for UI highlighting
        $plan['step_deps'] = $this->stepDeps($mode->value);

        return $plan;
    }

    /**
     * Load the connectivity step dependency matrix from config.
     *
     * @return array<string, mixed>
     */
    private function stepDeps(string $mode): array
    {
        $path = config_path('connectivity-step-deps.json');
        if (! file_exists($path)) {
            return [];
        }
        $all = json_decode(file_get_contents($path), true);

        return $all[$mode] ?? [];
    }

    /**
     * Validate connectivity configuration before provisioning.
     *
     * @return array{valid: bool, errors: string[], warnings: string[]}
     */
    public function validate(CloudAccount $account): array
    {
        $errors = [];
        $warnings = [];
        $mode = $account->connectivity_mode;
        $config = $account->connectivity_config ?? [];

        if ($mode === ConnectivityMode::None) {
            return ['valid' => true, 'errors' => [], 'warnings' => []];
        }

        // Provider-specific base validation
        if ($account->provider === 'azure') {
            if (empty($account->subscription_id)) {
                $errors[] = 'A subscription ID is required to provision Azure networking resources.';
            }
            if (empty($config['workload_subnet_prefix'] ?? null)) {
                $errors[] = 'Workload subnet prefix is required (e.g. 10.0.0.0/24).';
            }
        }

        if ($account->provider === 'aws') {
            if (empty($config['private_subnet_cidr'] ?? null)) {
                $errors[] = 'Workload subnet CIDR is required (e.g. 10.0.1.0/24).';
            }
            if (empty($config['key_name'] ?? null)) {
                $errors[] = 'An EC2 key pair name is required. Create one in EC2 → Key Pairs.';
            }
            if (empty($config['aws_region'] ?? null)) {
                $errors[] = 'AWS region is required.';
            }

            if (! preg_match('/^[a-z]{2}(?:-[a-z0-9]+)+-\d$/', (string) ($config['aws_region'] ?? ''))) {
                $errors[] = 'The AWS region format is invalid.';
            }
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,126}[A-Za-z0-9]$/', (string) ($config['key_name'] ?? ''))) {
                $errors[] = 'The EC2 key pair name contains unsupported characters.';
            }
            if (! preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{1,126}$/', (string) ($config['router_instance_name'] ?? 'intelliconops-wg-router'))) {
                $errors[] = 'The router instance name contains unsupported characters.';
            }

            $vpcCidr = $config['vpc_cidr'] ?? '10.1.0.0/16';
            $publicCidr = $config['public_subnet_cidr'] ?? '10.1.0.0/24';
            $privateCidr = $config['private_subnet_cidr'] ?? '';
            $wireGuardCidr = $config['wg_tunnel_subnet'] ?? '10.99.1.0/24';

            foreach (['VPC' => $vpcCidr, 'public subnet' => $publicCidr, 'workload subnet' => $privateCidr, 'WireGuard tunnel' => $wireGuardCidr] as $label => $cidr) {
                if ($cidr !== '' && $this->cidrToRange($cidr) === null) {
                    $errors[] = "The {$label} CIDR is not valid IPv4 CIDR notation.";
                }
            }

            if (! $this->cidrContainsCidr($vpcCidr, $publicCidr)) {
                $errors[] = 'The public subnet must be contained within the VPC CIDR.';
            }
            if ($privateCidr !== '' && ! $this->cidrContainsCidr($vpcCidr, $privateCidr)) {
                $errors[] = 'The workload subnet must be contained within the VPC CIDR.';
            }
            if ($privateCidr !== '' && $this->cidrsOverlap($publicCidr, $privateCidr)) {
                $errors[] = 'The public and workload subnets must not overlap.';
            }

            $routerIp = $config['router_private_ip'] ?? '10.1.0.10';
            if (! filter_var($routerIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) || ! $this->cidrContainsIp($publicCidr, $routerIp)) {
                $errors[] = 'The router private IP must be a valid address inside the public subnet.';
            }

            $hostIp = trim((string) ($config['host_public_ip'] ?? ''));
            if ($hostIp !== '' && ! filter_var($hostIp, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4)) {
                $errors[] = 'The host public IP must be a valid IPv4 address.';
            }

            $listenPort = filter_var($config['wg_listen_port'] ?? 51820, FILTER_VALIDATE_INT);
            if ($listenPort === false || $listenPort < 1 || $listenPort > 65535) {
                $errors[] = 'The WireGuard listen port must be between 1 and 65535.';
            }

            if (! in_array($config['router_instance_type'] ?? 't4g.nano', ['t4g.nano', 't3.nano', 't3.micro'], true)) {
                $errors[] = 'The router instance type is not in the approved demo allow-list.';
            }
        }

        if ($account->provider === 'gcp') {
            if (empty($config['gcp_region'] ?? null)) {
                $errors[] = 'GCP region is required.';
            }
            if (empty($config['gcp_subnet_cidr'] ?? null)) {
                $errors[] = 'Workload subnet CIDR is required (e.g. 10.154.0.0/20).';
            }
        }

        // Cross-account CIDR overlap check — prevents route conflicts when
        // multiple WireGuard tunnels are active simultaneously.
        $allAccounts = CloudAccount::where('id', '!=', $account->id)->get();
        foreach ($allAccounts as $other) {
            $otherConfig = $other->connectivity_config;
            $otherVpcCidr = $otherConfig['vpc_cidr'] ?? $otherConfig['workload_subnet_prefix'] ?? $otherConfig['vnet_address_space'] ?? null;
            $otherTunnelSubnet = $otherConfig['wg_tunnel_subnet'] ?? null;

            $myVpcCidr = $config['vpc_cidr'] ?? $config['workload_subnet_prefix'] ?? $config['vnet_address_space'] ?? null;
            $myTunnelSubnet = $config['wg_tunnel_subnet'] ?? null;

            if ($myVpcCidr && $otherVpcCidr && $this->cidrsOverlap($myVpcCidr, $otherVpcCidr)) {
                $errors[] = "VPC/workload CIDR {$myVpcCidr} overlaps with {$other->name}'s {$otherVpcCidr}. Simultaneous tunnels require unique, non-overlapping VPC CIDRs.";
            }
            if ($myTunnelSubnet && $otherTunnelSubnet && $this->cidrsOverlap($myTunnelSubnet, $otherTunnelSubnet)) {
                $errors[] = "WireGuard tunnel subnet {$myTunnelSubnet} overlaps with {$other->name}'s {$otherTunnelSubnet}. Each cloud account needs a unique tunnel subnet.";
            }
        }

        $vnetPrefix = $config['vnet_address_space'] ?? '10.0.0.0/16';

        if ($mode === ConnectivityMode::WslP2s) {
            if (empty($config['p2s_client_pool'] ?? null)) {
                $errors[] = 'P2S client address pool is required.';
            }
            if (! empty($config['p2s_client_pool']) && ! empty($config['gateway_subnet_prefix'])) {
                if ($this->cidrsOverlap($config['p2s_client_pool'], $config['gateway_subnet_prefix'])) {
                    $errors[] = 'P2S client pool and GatewaySubnet must not overlap.';
                }
            }
            if ($this->cidrsOverlap($config['p2s_client_pool'] ?? '', $vnetPrefix)) {
                $errors[] = 'P2S client pool must not overlap with the VNet address space.';
            }
        }

        if ($mode === ConnectivityMode::DigitalOcean) {
            $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.0.0/24';
            if ($this->cidrsOverlap($wgSubnet, $vnetPrefix)) {
                $errors[] = 'WireGuard tunnel subnet must not overlap with the VNet address space.';
            }
        }

        if ($mode === ConnectivityMode::AwsVpc) {
            $vpcCidr = $config['vpc_cidr'] ?? '10.1.0.0/16';
            $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.0.0/24';
            if ($this->cidrsOverlap($wgSubnet, $vpcCidr)) {
                $errors[] = 'WireGuard tunnel subnet must not overlap with the VPC CIDR.';
            }
        }

        if ($mode === ConnectivityMode::GcpVpc) {
            $subnetCidr = $config['gcp_subnet_cidr'] ?? '10.154.0.0/20';
            $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.2.0/24';
            if ($this->cidrsOverlap($wgSubnet, $subnetCidr)) {
                $errors[] = 'WireGuard tunnel subnet must not overlap with the GCP subnet CIDR.';
            }
        }

        return [
            'valid' => empty($errors),
            'errors' => $errors,
            'warnings' => $warnings,
        ];
    }

    public function isProvisioned(CloudAccount $account): bool
    {
        $state = $account->connectivity_state ?? [];

        return ($state['provisioned'] ?? false) === true;
    }

    /**
     * Generate teardown commands to remove provisioned Azure resources.
     *
     * @return array{commands: array<int, array{step: int, label: string, command: string, description: string}>, warnings: string[]}
     */
    public function generateTeardownPlan(CloudAccount $account): array
    {
        $mode = $account->connectivity_mode;
        $config = $account->connectivity_config ?? [];
        $rg = $config['vnet_resource_group'] ?? 'NetworkWatcherRG';
        $pipName = $config['gateway_pip_name'] ?? 'intelliconops-vpn-pip';

        if ($mode === ConnectivityMode::DigitalOcean) {
            $routerName = $config['router_vm_name'] ?? 'intelliconops-wg-router';
            $routerPipName = $config['router_pip_name'] ?? 'intelliconops-wg-router-pip';
            $nsgName = $config['nsg_name'] ?? 'intelliconops-workload-nsg';
            $vnet = $config['vnet_name'] ?? 'intelliconops-network1';
            $natGatewayName = $config['nat_gateway_name'] ?? 'intelliconops-workload-nat';
            $natPipName = $config['nat_public_ip_name'] ?? 'intelliconops-workload-nat-pip';
            $nicName = "{$routerName}-nic";
            $osDiskName = "{$routerName}Disk1";
            $osDiskName = "{$routerName}Disk1";

            return [
                'commands' => [
                    [
                        'step' => 1,
                        'label' => 'Delete WireGuard router VM',
                        'command' => "az vm delete -g {$rg} -n {$routerName} --yes --no-wait",
                        'description' => 'Deletes the router VM. The NIC and public IP remain and must be cleaned up separately.',
                    ],
                    [
                        'step' => 2,
                        'label' => 'Delete router NIC',
                        'command' => "az network nic delete -g {$rg} -n {$nicName}",
                        'description' => 'Removes the network interface. Safe to run after the VM deletion completes.',
                    ],
                    [
                        'step' => 3,
                        'label' => 'Delete router public IP',
                        'command' => "az network public-ip delete -g {$rg} -n {$routerPipName}",
                        'description' => 'Removes the public IP assigned to the router VM.',
                    ],
                    [
                        'step' => 4,
                        'label' => 'Detach workload NAT Gateway',
                        'command' => "az network vnet subnet update -g {$rg} --vnet-name {$vnet} -n default --remove natGateway",
                        'description' => 'Removes the NAT Gateway association from the workload subnet before deleting it.',
                    ],
                    [
                        'step' => 5,
                        'label' => 'Delete workload NAT Gateway',
                        'command' => "az network nat gateway delete -g {$rg} -n {$natGatewayName}",
                        'description' => 'Deletes the paid NAT Gateway resource.',
                    ],
                    [
                        'step' => 6,
                        'label' => 'Delete NAT public IP',
                        'command' => "az network public-ip delete -g {$rg} -n {$natPipName}",
                        'description' => 'Removes the public IP used exclusively for private workload outbound traffic.',
                    ],
                    [
                        'step' => 7,
                        'label' => 'Delete NSG',
                        'command' => "az network nsg delete -g {$rg} -n {$nsgName}",
                        'description' => 'Deletes the network security group. Optional if you plan to recreate connectivity.',
                    ],
                ],
                'warnings' => [
                    'After teardown, DO droplet can no longer reach workload VMs on private IPs.',
                    'Consider keeping the NSG if you plan to recreate the router VM later.',
                    'The WireGuard config on the DO droplet should also be removed: sudo systemctl disable --now wg-quick@wg0',
                ],
            ];
        }

        if ($mode === ConnectivityMode::AwsVpc) {
            $region = $config['aws_region'] ?? 'eu-west-2';
            $routerName = $config['router_instance_name'] ?? 'intelliconops-wg-router';
            $sgName = $config['sg_name'] ?? 'intelliconops-wg-sg';
            $profile = '--profile intelliconops';
            $regionFlag = "--region {$region}";
            $configuredVpc = $config['aws_vpc_id'] ?? '';
            $vpcLookup = $configuredVpc !== ''
                ? 'vpc_id='.escapeshellarg($configuredVpc)."; if ! aws ec2 describe-vpcs {$regionFlag} --vpc-ids \"\$vpc_id\" {$profile} >/dev/null 2>&1; then vpc_id=\$(aws ec2 describe-vpcs {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-vpc' 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'Vpcs[0].VpcId' --output text {$profile}); fi"
                : "vpc_id=\$(aws ec2 describe-vpcs {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-vpc' 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'Vpcs[0].VpcId' --output text {$profile})";

            return [
                'commands' => [
                    [
                        'step' => 1,
                        'label' => 'Terminate WireGuard EC2 router',
                        'command' => "instance_ids=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=tag:Name,Values={$routerName}\" 'Name=tag:ManagedBy,Values=IntelliconOps' 'Name=instance-state-name,Values=pending,running,stopping,stopped' --query 'Reservations[].Instances[].InstanceId' --output text {$profile}) && if [ -n \"\$instance_ids\" ] && [ \"\$instance_ids\" != \"None\" ]; then aws ec2 terminate-instances {$regionFlag} --instance-ids \$instance_ids {$profile} >/dev/null && aws ec2 wait instance-terminated {$regionFlag} --instance-ids \$instance_ids {$profile}; else echo 'No managed router instance found'; fi",
                        'description' => 'Terminates only the managed router instance and waits for its network interface to be released.',
                    ],
                    [
                        'step' => 2,
                        'label' => 'Release router Elastic IP',
                        'command' => "allocation_id=\$(aws ec2 describe-addresses {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-wg-router-eip' 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'Addresses[0].AllocationId' --output text {$profile}) && if [ -n \"\$allocation_id\" ] && [ \"\$allocation_id\" != \"None\" ]; then association_id=\$(aws ec2 describe-addresses {$regionFlag} --allocation-ids \"\$allocation_id\" --query 'Addresses[0].AssociationId' --output text {$profile}); if [ -n \"\$association_id\" ] && [ \"\$association_id\" != \"None\" ]; then aws ec2 disassociate-address {$regionFlag} --association-id \"\$association_id\" {$profile}; fi; aws ec2 release-address {$regionFlag} --allocation-id \"\$allocation_id\" {$profile}; else echo 'No managed router Elastic IP found'; fi",
                        'description' => 'Releases only the Elastic IP tagged for the WireGuard router.',
                    ],
                    [
                        'step' => 3,
                        'label' => 'Delete managed route tables',
                        'command' => "{$vpcLookup}; if [ -n \"\$vpc_id\" ] && [ \"\$vpc_id\" != \"None\" ]; then for rt_id in \$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'RouteTables[].RouteTableId' --output text {$profile}); do for association_id in \$(aws ec2 describe-route-tables {$regionFlag} --route-table-ids \"\$rt_id\" --query 'RouteTables[0].Associations[?Main!=`true`].RouteTableAssociationId' --output text {$profile}); do aws ec2 disassociate-route-table {$regionFlag} --association-id \"\$association_id\" {$profile}; done; aws ec2 delete-route-table {$regionFlag} --route-table-id \"\$rt_id\" {$profile}; done; else echo 'No managed VPC found'; fi",
                        'description' => 'Disassociates and deletes only route tables tagged as managed by IntelliconOps.',
                    ],
                    [
                        'step' => 4,
                        'label' => 'Delete managed subnets',
                        'command' => "{$vpcLookup}; if [ -n \"\$vpc_id\" ] && [ \"\$vpc_id\" != \"None\" ]; then for subnet_id in \$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'Subnets[].SubnetId' --output text {$profile}); do aws ec2 delete-subnet {$regionFlag} --subnet-id \"\$subnet_id\" {$profile}; done; else echo 'No managed VPC found'; fi",
                        'description' => 'Deletes only the public and workload subnets tagged as managed by IntelliconOps.',
                    ],
                    [
                        'step' => 5,
                        'label' => 'Delete demo security groups',
                        'command' => "{$vpcLookup}; if [ -n \"\$vpc_id\" ] && [ \"\$vpc_id\" != \"None\" ]; then for sg_name in {$sgName} intelliconops-workload-sg; do sg_id=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" \"Name=group-name,Values=\$sg_name\" 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'SecurityGroups[0].GroupId' --output text {$profile}) || exit 1; if [ -n \"\$sg_id\" ] && [ \"\$sg_id\" != \"None\" ]; then aws ec2 delete-security-group {$regionFlag} --group-id \"\$sg_id\" {$profile} || exit 1; fi; done; else echo 'No managed VPC found'; fi",
                        'description' => 'Deletes only the named router and workload groups tagged as managed by IntelliconOps in the demo VPC. In-use groups fail explicitly; workload VMs must be removed first.',
                    ],
                    [
                        'step' => 6,
                        'label' => 'Detach and delete Internet Gateway',
                        'command' => "{$vpcLookup}; if [ -n \"\$vpc_id\" ] && [ \"\$vpc_id\" != \"None\" ]; then igw_id=\$(aws ec2 describe-internet-gateways {$regionFlag} --filters \"Name=attachment.vpc-id,Values=\$vpc_id\" 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'InternetGateways[0].InternetGatewayId' --output text {$profile}); if [ -n \"\$igw_id\" ] && [ \"\$igw_id\" != \"None\" ]; then aws ec2 detach-internet-gateway {$regionFlag} --internet-gateway-id \"\$igw_id\" --vpc-id \"\$vpc_id\" {$profile} && aws ec2 delete-internet-gateway {$regionFlag} --internet-gateway-id \"\$igw_id\" {$profile}; fi; else echo 'No managed VPC found'; fi",
                        'description' => 'Detaches and deletes only the managed Internet Gateway.',
                    ],
                    [
                        'step' => 7,
                        'label' => 'Delete managed VPC',
                        'command' => "{$vpcLookup}; if [ -n \"\$vpc_id\" ] && [ \"\$vpc_id\" != \"None\" ]; then aws ec2 delete-vpc {$regionFlag} --vpc-id \"\$vpc_id\" {$profile}; else echo 'No managed VPC found'; fi",
                        'description' => 'Deletes the managed demo VPC after its dependencies have been removed.',
                    ],
                ],
                'warnings' => [
                    'Terminating the EC2 router permanently destroys the WireGuard tunnel endpoint.',
                    'The EC2 key pair and IAM Roles Anywhere identity are retained so the demo can be rebuilt later.',
                    'The saved worker WireGuard configuration is cleared only after every teardown step succeeds.',
                ],
            ];
        }

        if ($mode === ConnectivityMode::GcpVpc) {
            $region = $config['gcp_region'] ?? 'europe-west2';
            $routerName = $config['router_vm_name'] ?? 'intelliconops-wg-router';
            $fwRuleName = $config['fw_rule_name'] ?? 'intelliconops-wg-fw';

            return [
                'commands' => [
                    [
                        'step' => 1,
                        'label' => 'Delete WireGuard router VM',
                        'command' => "gcloud compute instances delete {$routerName} --zone={$region}-a --quiet",
                        'description' => 'Deletes the router VM. The static external IP remains and must be released separately.',
                    ],
                    [
                        'step' => 2,
                        'label' => 'Release static external IP',
                        'command' => "gcloud compute addresses delete intelliconops-wg-router-ip --region={$region} --quiet 2>/dev/null || echo 'IP already released or not found'",
                        'description' => 'Releases the reserved static external IP address.',
                    ],
                    [
                        'step' => 3,
                        'label' => 'Delete WireGuard firewall rule',
                        'command' => "gcloud compute firewall-rules delete {$fwRuleName} --quiet 2>/dev/null || echo 'Firewall rule already deleted or not found'",
                        'description' => 'Removes the firewall rule allowing WireGuard and SSH ingress.',
                    ],
                ],
                'warnings' => [
                    'After teardown, the worker can no longer reach workload VMs on private IPs.',
                    'The WireGuard config on the worker should also be removed: wg-quick down wg16 (if it was the GCP tunnel).',
                    'The VPC network and subnet are not deleted — only the router VM, IP, and firewall rules.',
                ],
            ];
        }

        return [
            'commands' => [],
            'warnings' => ['No resources to tear down for this connectivity mode.'],
        ];
    }

    /** @return array{status: string, message: string, resources: array<string, mixed>} */
    public function status(CloudAccount $account): array
    {
        $mode = $account->connectivity_mode;
        $state = $account->connectivity_state ?? [];

        if ($mode === ConnectivityMode::None) {
            return [
                'status' => 'not_configured',
                'message' => 'No connectivity mode selected.',
                'resources' => [],
            ];
        }

        if (! $this->isProvisioned($account)) {
            $providerName = match ($account->provider) {
                'aws' => 'AWS',
                'gcp' => 'GCP',
                default => 'Azure',
            };

            return [
                'status' => 'not_provisioned',
                'message' => "Connectivity mode is configured but {$providerName} resources have not been provisioned.",
                'resources' => [],
            ];
        }

        return [
            'status' => 'provisioned',
            'message' => match ($mode) {
                ConnectivityMode::DigitalOcean => 'WireGuard router VM is provisioned. Configure your host peer.',
                ConnectivityMode::AwsVpc => 'AWS VPC and WireGuard EC2 router are provisioned. Configure your host peer.',
                ConnectivityMode::GcpVpc => 'GCP VPC and WireGuard router VM are provisioned. Configure your host peer.',
                default => '',
            },
            'resources' => $state['resources'] ?? [],
        ];
    }

    /**
     * Build a quota- and availability-aware VM size finder for the given region.
     * It prints "RECOMMENDED_SIZE=<name>" for the smallest (1-2 vCPU) size that is
     * both offered in the region and within the subscription's remaining quota, so
     * Step 10 can create a router VM that will actually deploy.
     */
    private function azureSizeFinder(string $location): string
    {
        $script = <<<'BASH'
REGION="__REGION__"
az vm list-usage -l "$REGION" -o json > /tmp/wg_usage.json 2>/dev/null
az vm list-skus -l "$REGION" --resource-type virtualMachines -o json > /tmp/wg_skus.json 2>/dev/null
python3 - "$REGION" <<'PY'
import json, sys
region = sys.argv[1]
try:
    usage = json.load(open('/tmp/wg_usage.json'))
    skus = json.load(open('/tmp/wg_skus.json'))
except Exception as exc:
    print('ERROR: could not read Azure size/quota data: %s' % exc)
    sys.exit(1)
remaining = {}
for u in usage:
    name = (u.get('name') or {}).get('value')
    if not name:
        continue
    try:
        remaining[name] = int(u['limit']) - int(u['currentValue'])
    except Exception:
        pass
total_rem = remaining.get('cores', 10**9)
def location_blocked(s):
    for r in s.get('restrictions') or []:
        if r.get('type') == 'Location':
            return True
    return False
cands = []
for s in skus:
    if s.get('resourceType') != 'virtualMachines':
        continue
    caps = {c.get('name'): c.get('value') for c in (s.get('capabilities') or [])}
    try:
        vcpu = int(caps.get('vCPUs', '999'))
    except Exception:
        vcpu = 999
    if vcpu < 1 or vcpu > 2:
        continue
    # The router image (Ubuntu2404) is a Generation 2 image, so the size must
    # support Hypervisor Generation V2 or the deployment fails at boot.
    if 'V2' not in (caps.get('HyperVGenerations') or ''):
        continue
    if location_blocked(s):
        continue
    fam = s.get('family')
    rem = remaining.get(fam, 0)
    if rem >= vcpu and total_rem >= vcpu:
        cands.append((vcpu, s['name'], fam, rem))
cands.sort(key=lambda c: (c[0], c[1]))
if cands:
    print('RECOMMENDED_SIZE=' + cands[0][1])
    print('')
    print('Deployable 1-2 vCPU Gen2 sizes in %s (offered AND within quota):' % region)
    for vcpu, name, fam, rem in cands[:10]:
        print('  %-24s %d vCPU  family=%s  quota_left=%d' % (name, vcpu, fam, rem))
else:
    print('NO_SUITABLE_SIZE')
    print('')
    print('No 1-2 vCPU Gen2 size is both offered and within quota in %s.' % region)
    print('Total Regional vCPUs remaining: %d' % total_rem)
    print('Fix: change the Azure region field above and Save, then re-run this step,')
    print('or request a quota increase for a standard family in this region.')
PY
BASH;

        return str_replace('__REGION__', $location, $script);
    }

    private function wireguardRouterSetup(string $rg, string $routerName, string $pipName, string $wgSubnet, string $wgPort): string
    {
        $script = <<<'SHELL'
set -e
apt-get update -qq && apt-get install -y -qq wireguard

# Router keys (persisted)
if ! sudo test -f /etc/wireguard/privatekey; then
    mkdir -p /etc/wireguard
    wg genkey | tee /etc/wireguard/privatekey > /dev/null
    chmod 600 /etc/wireguard/privatekey
    wg pubkey < /etc/wireguard/privatekey > /etc/wireguard/publickey
fi
RTR_PRIV=$(cat /etc/wireguard/privatekey)
RTR_PUB=$(cat /etc/wireguard/publickey)

# Azure and Linux must both permit this VM to forward tunnel traffic. Persist
# the kernel setting so private automation still works after a router reboot.
printf 'net.ipv4.ip_forward=1\n' > /etc/sysctl.d/99-intelliconops-wireguard.conf
sysctl -w net.ipv4.ip_forward=1 >/dev/null

# Host keys
HOST_PRIV=$(wg genkey)
HOST_PUB=$(echo "$HOST_PRIV" | wg pubkey)

# Create the router interface once. Subsequent environment provisioning keeps
# every other peer and replaces only the peer owning this stage's tunnel IP.
if ! sudo test -f /etc/wireguard/wg0.conf; then
cat > /etc/wireguard/wg0.conf << WGCONF
[Interface]
Address = WG_PREFIX.2/24
ListenPort = WG_PORT
PrivateKey = $RTR_PRIV
PostUp = iptables -A FORWARD -i wg0 -j ACCEPT; iptables -t nat -A POSTROUTING -o eth0 -j MASQUERADE
PostDown = iptables -D FORWARD -i wg0 -j ACCEPT; iptables -t nat -D POSTROUTING -o eth0 -j MASQUERADE
WGCONF
fi

__UPSERT_WG_PEER__
upsert_wg_peer WG_HOST_IP/32 "$HOST_PUB"

systemctl enable wg-quick@wg0 2>/dev/null || true
systemctl restart wg-quick@wg0 2>/dev/null || wg-quick up wg0

# Output the host config wrapped in markers. The router public IP endpoint is a
# placeholder (__ROUTER_PUBIP__) that the worker substitutes with the real IP,
# because Azure IMDS does not expose Standard-SKU public IPs from inside the VM.
printf '__WGHOST_BEGIN__\n[Interface]\nAddress = WG_HOST_IP/32\nPrivateKey = %s\n\n[Peer]\nPublicKey = %s\nEndpoint = __ROUTER_PUBIP__:WG_PORT\nAllowedIPs = WL_SUBNET, WG_PREFIX.2/32\nPersistentKeepalive = 25\n__WGHOST_END__\n' "$HOST_PRIV" "$RTR_PUB"
SHELL;

        $wgPrefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');

        $script = str_replace(
            ['__UPSERT_WG_PEER__', 'WG_HOST_IP', 'WG_PREFIX', 'WG_PORT', 'WL_SUBNET'],
            [$this->wireguardPeerUpsertScript(), $this->hostTunnelIp($wgPrefix), $wgPrefix, $wgPort, '10.0.0.0/16'],
            $script,
        );

        // The outer command runs inside the worker (where `az` is authenticated),
        // so it can read the router's real public IP from the Azure control plane
        // and substitute it into the captured host config. This replaces the old
        // in-VM IMDS lookup, which returns empty for Standard-SKU public IPs.
        return sprintf(
            'PUBIP=$(az network public-ip show -g %s -n %s --query ipAddress -o tsv); '
            .'az vm run-command invoke -g %s -n %s --command-id RunShellScript --scripts %s --query %s -o tsv '
            .'| sed "s/__ROUTER_PUBIP__/$PUBIP/g"',
            escapeshellarg($rg),
            escapeshellarg($pipName),
            escapeshellarg($rg),
            escapeshellarg($routerName),
            escapeshellarg($script),
            escapeshellarg('value[0].message'),
        );
    }

    private function nonePlan(): array
    {
        return [
            'commands' => [],
            'manual_steps' => [],
            'warnings' => [
                'No private connectivity is configured. Workload VMs will not be reachable on their private IPs.',
            ],
        ];
    }

    private function hostSetupScript(string $wgSubnet, string $wgPort): string
    {
        $wgPrefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');
        $routerTunnelIp = "{$wgPrefix}.2";

        // A quoted heredoc (<<'WGEOF') prints everything literally — no shell
        // escaping, nested-quote, or parenthesis problems. The output is a
        // self-contained setup script the user saves and runs on THEIR host.
        // WSL/Docker detection happens at runtime on the host, not here.
        return <<<CMD
cat <<'WGEOF'
#!/usr/bin/env bash
# IntelliconOps WireGuard host setup — save as wg-setup.sh, then run:
#   sudo bash wg-setup.sh
# Paste the [HOST CONFIG] block from Step 12 when prompted, then press Ctrl-D.
set -euo pipefail

echo "Paste the WireGuard host config from Step 12, then press Ctrl-D:"
CONFIG="\$(cat)"

if ! printf '%s' "\$CONFIG" | grep -q '\[Interface\]'; then
  echo "ERROR: that does not look like a WireGuard config (no [Interface] section)." >&2
  exit 1
fi

# 1. Install WireGuard if missing
if ! command -v wg >/dev/null 2>&1; then
  apt-get update -qq && apt-get install -y -qq wireguard
fi

# 2. Save config
install -d -m 700 /etc/wireguard
printf '%s\\n' "\$CONFIG" > /etc/wireguard/wg0.conf
chmod 600 /etc/wireguard/wg0.conf

# 3. Enable IP forwarding
sysctl -w net.ipv4.ip_forward=1 >/dev/null

# 4. Start the tunnel
systemctl enable wg-quick@wg0 2>/dev/null || true
systemctl restart wg-quick@wg0 2>/dev/null || wg-quick up wg0

# 5. Detect WSL2 — Docker there runs in a separate VM and needs a NAT bridge
IS_WSL=0
if grep -qiE 'microsoft|wsl' /proc/version 2>/dev/null; then IS_WSL=1; fi

if [ "\$IS_WSL" = "1" ] && ip link show docker0 >/dev/null 2>&1; then
  iptables -t nat -C POSTROUTING -s 192.168.0.0/16 -o wg0 -j MASQUERADE 2>/dev/null || \
    iptables -t nat -A POSTROUTING -s 192.168.0.0/16 -o wg0 -j MASQUERADE
  iptables -C FORWARD -i wg0 -o docker0 -j ACCEPT 2>/dev/null || \
    iptables -A FORWARD -i wg0 -o docker0 -j ACCEPT
  iptables -C FORWARD -i docker0 -o wg0 -j ACCEPT 2>/dev/null || \
    iptables -A FORWARD -i docker0 -o wg0 -j ACCEPT
  echo "WSL2 detected: Docker-to-WireGuard NAT bridge configured."
  echo "To persist: apt-get install -y iptables-persistent && iptables-save > /etc/iptables/rules.v4"
else
  echo "Standard Docker host: no extra NAT rules needed."
fi

echo
echo "=== WireGuard status ==="
wg show
echo
echo "=== Connectivity check ==="
if ping -c 2 -W 3 {$routerTunnelIp} >/dev/null 2>&1; then
  echo "OK: router reachable at {$routerTunnelIp} over the tunnel."
else
  echo "WARN: could not ping {$routerTunnelIp} yet. Give it a few seconds, then run: wg show"
fi
echo "Done. Return to the connectivity page and run the verification steps."
WGEOF
CMD;
    }

    private function hostWireGuardInstructions(): string
    {
        $isWsl = PHP_OS_FAMILY === 'Linux' && str_contains(strtolower(php_uname('r')), 'microsoft');

        $base = 'The Step 12 output above is your complete WireGuard config. Copy it and save as /etc/wireguard/wg0.conf, then run: sudo apt install -y wireguard && sudo systemctl enable --now wg-quick@wg0. Verify with: sudo wg show.';

        if ($isWsl) {
            return $base.' You are on WSL2 — Docker containers run in a separate VM and cannot reach wg0 by default. After starting WireGuard, also run: sudo iptables -t nat -A POSTROUTING -s 192.168.0.0/16 -o wg0 -j MASQUERADE && sudo iptables -A FORWARD -i wg0 -o docker0 -j ACCEPT && sudo iptables -A FORWARD -i docker0 -o wg0 -j ACCEPT. Persist with: sudo apt install -y iptables-persistent && sudo iptables-save | sudo tee /etc/iptables/rules.v4.';
        }

        return $base.' Standard Linux Docker — no extra iptables rules needed. Docker bridge NAT handles routing to wg0 automatically.';
    }

    private function digitalOceanPlan(CloudAccount $account): array
    {
        $config = $account->connectivity_config ?? [];
        $rg = $config['vnet_resource_group'] ?? 'NetworkWatcherRG';
        $vnet = $config['vnet_name'] ?? 'intelliconops-network1';
        $location = $config['location'] ?? 'uksouth';
        $workloadPrefix = $config['workload_subnet_prefix'] ?? '10.0.0.0/24';
        $routerIp = $config['azure_router_private_ip'] ?? '10.0.0.100';
        $routerName = $config['router_vm_name'] ?? 'intelliconops-wg-router';
        $routerSize = $config['azure_router_vm_size'] ?? 'Standard_D2s_v5';
        $pipName = $config['router_pip_name'] ?? 'intelliconops-wg-router-pip';
        $nsgName = $config['nsg_name'] ?? 'intelliconops-workload-nsg';
        $natGatewayName = $config['nat_gateway_name'] ?? 'intelliconops-workload-nat';
        $natPipName = $config['nat_public_ip_name'] ?? 'intelliconops-workload-nat-pip';
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.0.0/24';
        $wgPort = $config['wg_listen_port'] ?? '51820';
        $doIp = $config['do_public_ip'] ?? '';

        // The release-stage host address is environment-specific; the router is .2.
        $wgPrefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');
        $hostTunnelIp = $this->hostTunnelIp($wgPrefix);
        $routerTunnelIp = "{$wgPrefix}.2";

        $tcpCheck = static function (string $host, string $message): string {
            $python = sprintf(
                'import socket; s=socket.create_connection((%s, 22), 5); print(%s); s.close()',
                json_encode($host, JSON_THROW_ON_ERROR),
                json_encode($message, JSON_THROW_ON_ERROR),
            );

            return 'python3 -c '.escapeshellarg($python);
        };

        $handshakeScript = <<<'SHELL'
if sudo wg show wg0 latest-handshakes | awk '$2 > systime() - 180 { found=1 } END { exit !found }'; then
    echo WIREGUARD_HANDSHAKE_OK
else
    echo WIREGUARD_HANDSHAKE_STALE
    exit 1
fi
SHELL;

        $handshakeCheck = sprintf(
            'az vm run-command invoke -g %s -n %s --command-id RunShellScript --scripts %s --query %s -o tsv | grep -q WIREGUARD_HANDSHAKE_OK && echo %s || (echo %s; exit 1)',
            escapeshellarg($rg),
            escapeshellarg($routerName),
            escapeshellarg($handshakeScript),
            escapeshellarg('value[0].message'),
            escapeshellarg('Recent WireGuard handshake confirmed'),
            escapeshellarg('No recent WireGuard handshake was reported by the router'),
        );

        return [
            'commands' => [
                [
                    'step' => 1,
                    'label' => 'Update workload subnet',
                    'command' => "az network vnet subnet update -g {$rg} --vnet-name {$vnet} -n default --address-prefix {$workloadPrefix}",
                    'description' => 'Ensures the workload subnet has a defined address prefix.',
                ],
                [
                    'step' => 2,
                    'label' => 'Create workload NSG',
                    'command' => "az network nsg create -g {$rg} -n {$nsgName} --location {$location}",
                    'description' => 'Creates the network security group.',
                ],
                [
                    'step' => 3,
                    'label' => 'Allow WireGuard from your host',
                    'command' => $doIp ? "az network nsg rule create -g {$rg} --nsg-name {$nsgName} -n AllowWireGuard --priority 100 --direction Inbound --protocol Udp --destination-port-ranges {$wgPort} --source-address-prefixes {$doIp}/32 --access Allow" : "az network nsg rule create -g {$rg} --nsg-name {$nsgName} -n AllowWireGuard --priority 100 --direction Inbound --protocol Udp --destination-port-ranges {$wgPort} --source-address-prefixes Internet --access Allow",
                    'description' => $doIp ? 'Allows WireGuard UDP traffic only from your specified IP for defense-in-depth.' : 'Allows WireGuard UDP from any source. WireGuard silently drops unauthenticated packets — this is safe. No need to update when your ISP changes your IP.',
                ],
                [
                    'step' => 4,
                    'label' => 'Allow SSH from WireGuard tunnel',
                    'command' => "az network nsg rule create -g {$rg} --nsg-name {$nsgName} -n AllowSshFromWireGuard --priority 110 --direction Inbound --protocol Tcp --destination-port-ranges 22 --source-address-prefixes {$wgSubnet} --access Allow",
                    'description' => 'Allows SSH from the WireGuard tunnel subnet to workload VMs.',
                ],
                [
                    'step' => 5,
                    'label' => 'Associate NSG with workload subnet',
                    'command' => "az network vnet subnet update -g {$rg} --vnet-name {$vnet} -n default --network-security-group {$nsgName}",
                    'description' => 'Applies the NSG to the workload subnet.',
                ],
                [
                    'step' => 6,
                    'label' => 'Create workload NAT public IP',
                    'command' => "az network public-ip create -g {$rg} -n {$natPipName} --location {$location} --sku Standard --allocation-method Static",
                    'description' => 'Creates the dedicated public egress address used by the NAT Gateway. Workload VMs remain private.',
                ],
                [
                    'step' => 7,
                    'label' => 'Create workload NAT Gateway',
                    'command' => "az network nat gateway create -g {$rg} -n {$natGatewayName} --location {$location} --public-ip-addresses {$natPipName} --idle-timeout 10",
                    'description' => 'Creates explicit outbound internet connectivity for private workload VMs. This Azure resource has an ongoing hourly and data-processing cost.',
                ],
                [
                    'step' => 8,
                    'label' => 'Associate NAT Gateway with workload subnet',
                    'command' => "az network vnet subnet update -g {$rg} --vnet-name {$vnet} -n default --nat-gateway {$natGatewayName}",
                    'description' => 'Enables private workload VMs to reach package repositories without assigning them individual public IPs.',
                ],
                [
                    'step' => 9,
                    'label' => 'Check quota & pick a router size',
                    'command' => $this->azureSizeFinder($location),
                    'description' => 'Finds a 1-2 vCPU VM size that is BOTH offered in this region AND within your subscription quota, then prints RECOMMENDED_SIZE. The app captures this automatically so Step 10 creates a VM that will actually deploy. If it prints NO_SUITABLE_SIZE, change the Azure region above and Save (or request a quota increase), then re-run this step.',
                ],
                [
                    'step' => 10,
                    'label' => 'Create WireGuard router VM',
                    'command' => "az vm create -g {$rg} -n {$routerName} --image Ubuntu2404 --size {$routerSize} --vnet-name {$vnet} --subnet default --private-ip-address {$routerIp} --public-ip-address {$pipName} --public-ip-sku Standard --storage-sku StandardSSD_LRS --admin-username intelliconops --generate-ssh-keys --nsg '' && router_nic=\$(az vm show -g {$rg} -n {$routerName} --query 'networkProfile.networkInterfaces[0].id' -o tsv) && az network nic update --ids \"\$router_nic\" --ip-forwarding true",
                    'description' => 'Creates the router VM with a static private IP, then enables Azure NIC IP forwarding so WireGuard traffic can reach workload VMs. Uses the size auto-selected by Step 9 (falls back to the configured size). The OS disk is pinned to StandardSSD_LRS.',
                ],
                [
                    'step' => 11,
                    'label' => 'Install WireGuard on router',
                    'command' => "az vm run-command invoke -g {$rg} -n {$routerName} --command-id RunShellScript --scripts 'sudo apt update && sudo apt install -y wireguard && echo WIREGUARD_INSTALLED' --query 'value[0].message' -o tsv",
                    'description' => 'Uses Azure Run Command to install WireGuard on the router VM. No SSH needed.',
                ],
                [
                    'step' => 12,
                    'label' => 'Configure WireGuard on router & capture host config',
                    'command' => $this->wireguardRouterSetup($rg, $routerName, $pipName, $wgSubnet, $wgPort),
                    'description' => 'Generates keys, creates wg0.conf on the router with MASQUERADE rules, starts the service. The host-side tunnel config (including the router public IP endpoint) is captured automatically and used by Step 13 — no copy/paste needed.',
                ],
                [
                    'step' => 13,
                    'label' => 'Connect worker to the tunnel (automatic)',
                    'command' => 'AUTOMATIC: applies the WireGuard config captured in Step 12 inside the worker container and brings up wg0. No host commands required.',
                    'description' => 'One click: pushes the host config captured in Step 12 into the Python worker, writes /etc/wireguard/wg0.conf, and runs wg-quick up wg0 inside the container. The worker can then reach Azure workload VMs on their private IPs. Re-run this after restarting the worker.',
                ],
            ],
            'manual_steps' => [],
            // Verification commands — check that the tunnel is working
            'verify_commands' => [
                [
                    'step' => 14,
                    'label' => 'Verify WireGuard tunnel — router reachable',
                    'command' => $tcpCheck($routerTunnelIp, 'Router reachable via WireGuard'),
                    'description' => 'Checks that TCP port 22 on the router tunnel IP is reachable from inside the Python worker container.',
                ],
                [
                    'step' => 15,
                    'label' => 'Verify WireGuard tunnel — workload route',
                    'command' => $tcpCheck($routerIp, 'Azure VNet reachable via WireGuard'),
                    'description' => 'Confirms that the worker can reach the router private IP in the Azure workload subnet over TCP port 22.',
                ],
                [
                    'step' => 16,
                    'label' => 'Verify WireGuard handshake',
                    'command' => $handshakeCheck,
                    'description' => 'Uses Azure Run Command on the router VM to confirm that WireGuard has recorded a handshake in the last three minutes.',
                ],
            ],
            'warnings' => [
                'The router VM costs a few dollars per month and must remain running for the tunnel to work.',
                'The workload NAT Gateway and its public IP have ongoing Azure hourly and data-processing charges.',
                'The router VM has a public IP. The NSG allows WireGuard UDP from any source — WireGuard silently drops unauthenticated packets, so this is safe.',
                'Both peer keys are auto-generated. The host config output is ready to use — save it as /etc/wireguard/wg0.conf.',
            ],
        ];
    }

    private function awsVpcPlan(CloudAccount $account): array
    {
        $config = $account->connectivity_config ?? [];
        $region = $config['aws_region'] ?? 'eu-west-2';
        $vpcCidr = $config['vpc_cidr'] ?? '10.1.0.0/16';
        $publicCidr = $config['public_subnet_cidr'] ?? '10.1.0.0/24';
        $privateCidr = $config['private_subnet_cidr'] ?? '10.1.1.0/24';
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.0.0/24';
        $wgPort = $config['wg_listen_port'] ?? '51820';
        $instanceType = $config['router_instance_type'] ?? 't4g.nano';
        $routerIp = $config['router_private_ip'] ?? '10.1.0.10';
        $keyName = $config['key_name'] ?? '';

        // The release-stage host address is environment-specific; the router is .2.
        $wgPrefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');
        $hostTunnelIp = $this->hostTunnelIp($wgPrefix);
        $routerTunnelIp = "{$wgPrefix}.2";

        // t4g.* instances are ARM (Graviton) — use arm64 AMI; everything else is x86_64
        $amiArch = str_contains($instanceType, 't4g') ? 'arm64' : 'amd64';
        $hostIp = $config['host_public_ip'] ?? '';

        $sgName = $config['sg_name'] ?? 'intelliconops-wg-sg';
        $routerName = $config['router_instance_name'] ?? 'intelliconops-wg-router';

        // If the VPC ID was captured from a previous Step-1 run, use it
        // directly instead of the unreliable tag-based Vpcs[0] lookup.
        $vpcId = $config['aws_vpc_id'] ?? null;

        $profileFlag = '--profile intelliconops';
        $regionFlag = "--region {$region}";
        $sshKeyPath = '/workspace/aws/intelliconops-key.pem';
        $ensureKeyPair = "if ! aws ec2 describe-key-pairs {$regionFlag} --key-names {$keyName} {$profileFlag} >/dev/null 2>&1; then test -r {$sshKeyPath} || { echo 'The mounted EC2 private key is missing.' >&2; exit 1; }; ssh-keygen -y -f {$sshKeyPath} > /tmp/intelliconops-key.pub && aws ec2 import-key-pair {$regionFlag} --key-name {$keyName} --public-key-material fileb:///tmp/intelliconops-key.pub {$profileFlag} >/dev/null && rm -f /tmp/intelliconops-key.pub && echo 'Imported the existing public key into EC2'; else echo 'EC2 key pair already exists'; fi";

        // VPC ID for shell commands: either the captured ID (preferred) or a
        // tag-based lookup that works ONLY when exactly one VPC has the tag.
        $vpcLookup = $vpcId !== null
            ? 'echo '.escapeshellarg($vpcId)
            : "aws ec2 describe-vpcs {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-vpc' --query 'Vpcs[0].VpcId' --output text {$profileFlag}";

        $ensureWorkloadGroup = "workload_sg=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=group-name,Values=intelliconops-workload-sg' --query 'SecurityGroups[0].GroupId' --output text {$profileFlag}) && if [ \"\$workload_sg\" = None ] || [ -z \"\$workload_sg\" ]; then workload_sg=\$(aws ec2 create-security-group {$regionFlag} --group-name intelliconops-workload-sg --description 'IntelliconOps private demo workloads' --vpc-id \"\$vpc_id\" --tag-specifications 'ResourceType=security-group,Tags=[{Key=Name,Value=intelliconops-workload-sg},{Key=ManagedBy,Value=IntelliconOps}]' --query GroupId --output text {$profileFlag}) || exit 1; fi && echo \"Workload SG: \$workload_sg\"";
        $workloadIngress = "workload_sg=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=group-name,Values=intelliconops-workload-sg' --query 'SecurityGroups[0].GroupId' --output text {$profileFlag}) && test -n \"\$workload_sg\" && test \"\$workload_sg\" != None && error_file=\$(mktemp) && for cidr in {$vpcCidr} {$wgSubnet}; do if aws ec2 authorize-security-group-ingress {$regionFlag} --group-id \"\$workload_sg\" --protocol -1 --cidr \"\$cidr\" {$profileFlag} 2> \"\$error_file\"; then :; elif grep -q InvalidPermission.Duplicate \"\$error_file\"; then :; else cat \"\$error_file\" >&2; rm -f \"\$error_file\"; exit 1; fi; done && rm -f \"\$error_file\" && echo 'Private workload ingress ready'";

        $tcpCheck = static function (string $host, string $message): string {
            $python = sprintf(
                'import socket; s=socket.create_connection((%s, 22), 5); print(%s); s.close()',
                json_encode($host, JSON_THROW_ON_ERROR),
                json_encode($message, JSON_THROW_ON_ERROR),
            );

            return 'python3 -c '.escapeshellarg($python);
        };

        $awsRouterSetupScript = <<<'SHELL'
set -e
install -d -m 700 /etc/wireguard
if ! sudo test -f /etc/wireguard/privatekey; then
    wg genkey | tee /etc/wireguard/privatekey > /dev/null
    chmod 600 /etc/wireguard/privatekey
fi
ROUTER_PRIV=$(cat /etc/wireguard/privatekey)
ROUTER_PUB=$(printf '%s' "$ROUTER_PRIV" | wg pubkey)
printf '%s\n' "$ROUTER_PUB" > /etc/wireguard/publickey

HOST_PRIV=$(wg genkey)
HOST_PUB=$(printf '%s' "$HOST_PRIV" | wg pubkey)
UPLINK=$(ip -o -4 route show default | awk '{print $5; exit}')
if [ -z "$UPLINK" ]; then
    echo "Could not determine the router uplink interface." >&2
    exit 1
fi

if ! sudo test -f /etc/wireguard/wg0.conf; then
    touch /etc/wireguard/wg0.conf
fi
PEERS_FILE=$(mktemp)
awk 'BEGIN { peer=0 } /^\[Peer\]/{peer=1} peer{print}' /etc/wireguard/wg0.conf > "$PEERS_FILE"
cat > /etc/wireguard/wg0.conf <<EOF
[Interface]
Address = __ROUTER_TUNNEL_IP__/24
ListenPort = __WG_PORT__
PrivateKey = $ROUTER_PRIV
PostUp = iptables -C FORWARD -i wg0 -j ACCEPT 2>/dev/null || iptables -A FORWARD -i wg0 -j ACCEPT; iptables -C FORWARD -s __WORKLOAD_CIDR__ -j ACCEPT 2>/dev/null || iptables -A FORWARD -s __WORKLOAD_CIDR__ -j ACCEPT; iptables -C FORWARD -d __WORKLOAD_CIDR__ -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT 2>/dev/null || iptables -A FORWARD -d __WORKLOAD_CIDR__ -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT; iptables -t nat -C POSTROUTING -s __WORKLOAD_CIDR__ -o $UPLINK -j MASQUERADE 2>/dev/null || iptables -t nat -A POSTROUTING -s __WORKLOAD_CIDR__ -o $UPLINK -j MASQUERADE
PostDown = iptables -D FORWARD -i wg0 -j ACCEPT 2>/dev/null || true; iptables -D FORWARD -s __WORKLOAD_CIDR__ -j ACCEPT 2>/dev/null || true; iptables -D FORWARD -d __WORKLOAD_CIDR__ -m conntrack --ctstate RELATED,ESTABLISHED -j ACCEPT 2>/dev/null || true; iptables -t nat -D POSTROUTING -s __WORKLOAD_CIDR__ -o $UPLINK -j MASQUERADE 2>/dev/null || true
EOF
cat "$PEERS_FILE" >> /etc/wireguard/wg0.conf
rm -f "$PEERS_FILE"
chmod 600 /etc/wireguard/wg0.conf

__UPSERT_WG_PEER__
upsert_wg_peer __HOST_TUNNEL_IP__/32 "$HOST_PUB"

systemctl enable wg-quick@wg0 2>/dev/null || true
systemctl restart wg-quick@wg0 2>/dev/null || {
    wg-quick down wg0 2>/dev/null || true
    wg-quick up wg0
}

echo "ROUTER_PUBLIC_KEY=$ROUTER_PUB"
echo "HOST_PRIVATE_KEY=$HOST_PRIV"
SHELL;
        $awsRouterSetupScript = str_replace(
            ['__UPSERT_WG_PEER__', '__ROUTER_TUNNEL_IP__', '__HOST_TUNNEL_IP__', '__WG_PORT__', '__WORKLOAD_CIDR__'],
            [$this->wireguardPeerUpsertScript(), $routerTunnelIp, $hostTunnelIp, $wgPort, $privateCidr],
            $awsRouterSetupScript,
        );
        $awsRouterSetupEncoded = base64_encode($awsRouterSetupScript);
        $awsRouterSetupCommand = "vpc_id=\$({$vpcLookup}) && router_ip=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values={$routerName}' 'Name=instance-state-name,Values=running' --query 'Reservations[0].Instances[0].PublicIpAddress' --output text {$profileFlag})"
            .' && echo "Router IP: $router_ip"'
            .' && OUTPUT=$(printf %s '.escapeshellarg($awsRouterSetupEncoded)." | ssh -i /workspace/aws/intelliconops-key.pem -o StrictHostKeyChecking=accept-new ubuntu@\$router_ip 'base64 -d | sudo bash')"
            ." && router_pub=\$(printf '%s\\n' \"\$OUTPUT\" | grep 'ROUTER_PUBLIC_KEY=' | cut -d= -f2-)"
            ." && host_priv=\$(printf '%s\\n' \"\$OUTPUT\" | grep 'HOST_PRIVATE_KEY=' | cut -d= -f2-)"
            ." && printf '__WGHOST_BEGIN__\\n[Interface]\\nAddress = {$hostTunnelIp}/32\\nPrivateKey = %s\\n\\n[Peer]\\nPublicKey = %s\\nEndpoint = %s:{$wgPort}\\nAllowedIPs = {$vpcCidr}, {$routerTunnelIp}/32\\nPersistentKeepalive = 25\\n__WGHOST_END__\\n' \"\$host_priv\" \"\$router_pub\" \"\$router_ip\"";

        return [
            'commands' => [
                [
                    'step' => 1,
                    'label' => 'Create or reuse VPC',
                    'command' => "vpc_ids=\$(aws ec2 describe-vpcs {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-vpc' 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'Vpcs[].VpcId' --output text {$profileFlag}) && set -- \$vpc_ids && if [ \$# -gt 1 ]; then echo 'Multiple managed IntelliconOps VPCs found; refusing an ambiguous rebuild.' >&2; exit 1; elif [ \$# -eq 1 ]; then vpc_id=\$1; else vpc_id=\$(aws ec2 create-vpc {$regionFlag} --cidr-block {$vpcCidr} --tag-specifications 'ResourceType=vpc,Tags=[{Key=Name,Value=intelliconops-vpc},{Key=ManagedBy,Value=IntelliconOps}]' --query 'Vpc.VpcId' --output text {$profileFlag}); fi && echo \"VPC_ID:\$vpc_id\"",
                    'description' => 'Reuses the single managed demo VPC or creates it when absent. Refuses ambiguous duplicate VPCs.',
                ],
                [
                    'step' => 2,
                    'label' => 'Enable DNS hostnames',
                    'command' => "vpc_id=\$({$vpcLookup}) && aws ec2 modify-vpc-attribute {$regionFlag} --vpc-id \"\$vpc_id\" --enable-dns-hostnames {$profileFlag} && aws ec2 modify-vpc-attribute {$regionFlag} --vpc-id \"\$vpc_id\" --enable-dns-support {$profileFlag}",
                    'description' => 'Enables DNS hostname resolution in the VPC.',
                ],
                [
                    'step' => 3,
                    'label' => 'Create or reuse Internet Gateway',
                    'command' => "vpc_id=\$({$vpcLookup}) && igw_id=\$(aws ec2 describe-internet-gateways {$regionFlag} --filters \"Name=attachment.vpc-id,Values=\$vpc_id\" --query 'InternetGateways[0].InternetGatewayId' --output text {$profileFlag}) && if [ \"\$igw_id\" = \"None\" ] || [ -z \"\$igw_id\" ]; then igw_id=\$(aws ec2 describe-internet-gateways {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-igw' 'Name=tag:ManagedBy,Values=IntelliconOps' --query 'InternetGateways[0].InternetGatewayId' --output text {$profileFlag}); if [ \"\$igw_id\" = \"None\" ] || [ -z \"\$igw_id\" ]; then igw_id=\$(aws ec2 create-internet-gateway {$regionFlag} --tag-specifications 'ResourceType=internet-gateway,Tags=[{Key=Name,Value=intelliconops-igw},{Key=ManagedBy,Value=IntelliconOps}]' --query 'InternetGateway.InternetGatewayId' --output text {$profileFlag}); fi; aws ec2 attach-internet-gateway {$regionFlag} --vpc-id \"\$vpc_id\" --internet-gateway-id \"\$igw_id\" {$profileFlag}; fi && echo \"IGW: \$igw_id\"",
                    'description' => 'Creates or reuses and attaches the managed Internet Gateway.',
                ],
                [
                    'step' => 4,
                    'label' => 'Create or reuse public subnet',
                    'command' => "vpc_id=\$({$vpcLookup}) && subnet_id=\$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-public-subnet' --query 'Subnets[0].SubnetId' --output text {$profileFlag}) && if [ \"\$subnet_id\" = \"None\" ] || [ -z \"\$subnet_id\" ]; then subnet_id=\$(aws ec2 create-subnet {$regionFlag} --vpc-id \"\$vpc_id\" --cidr-block {$publicCidr} --availability-zone {$region}a --tag-specifications 'ResourceType=subnet,Tags=[{Key=Name,Value=intelliconops-public-subnet},{Key=ManagedBy,Value=IntelliconOps}]' --query 'Subnet.SubnetId' --output text {$profileFlag}); fi && echo \"Public subnet: \$subnet_id\"",
                    'description' => 'Creates or reuses the public subnet for the WireGuard router.',
                ],
                [
                    'step' => 5,
                    'label' => 'Create or reuse private workload subnet',
                    'command' => "vpc_id=\$({$vpcLookup}) && subnet_id=\$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-workload-subnet' --query 'Subnets[0].SubnetId' --output text {$profileFlag}) && if [ \"\$subnet_id\" = \"None\" ] || [ -z \"\$subnet_id\" ]; then subnet_id=\$(aws ec2 create-subnet {$regionFlag} --vpc-id \"\$vpc_id\" --cidr-block {$privateCidr} --availability-zone {$region}a --tag-specifications 'ResourceType=subnet,Tags=[{Key=Name,Value=intelliconops-workload-subnet},{Key=ManagedBy,Value=IntelliconOps}]' --query 'Subnet.SubnetId' --output text {$profileFlag}); fi && echo \"Workload subnet: \$subnet_id\"",
                    'description' => 'Creates or reuses the private subnet where workload VMs are placed.',
                ],
                [
                    'step' => 6,
                    'label' => 'Create public route table and add IGW route',
                    'command' => "vpc_id=\$({$vpcLookup}) && igw_id=\$(aws ec2 describe-internet-gateways {$regionFlag} --filters \"Name=attachment.vpc-id,Values=\$vpc_id\" --query 'InternetGateways[0].InternetGatewayId' --output text {$profileFlag}) && rt_id=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-public-rt' --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && if [ \"\$rt_id\" = \"None\" ] || [ -z \"\$rt_id\" ]; then rt_id=\$(aws ec2 create-route-table {$regionFlag} --vpc-id \"\$vpc_id\" --tag-specifications 'ResourceType=route-table,Tags=[{Key=Name,Value=intelliconops-public-rt},{Key=ManagedBy,Value=IntelliconOps}]' --query 'RouteTable.RouteTableId' --output text {$profileFlag}); fi && if aws ec2 create-route {$regionFlag} --route-table-id \"\$rt_id\" --destination-cidr-block 0.0.0.0/0 --gateway-id \"\$igw_id\" {$profileFlag} >/dev/null 2>&1; then :; else aws ec2 replace-route {$regionFlag} --route-table-id \"\$rt_id\" --destination-cidr-block 0.0.0.0/0 --gateway-id \"\$igw_id\" {$profileFlag} >/dev/null; fi && echo \"Public RT: \$rt_id\"",
                    'description' => 'Creates (or reuses) the public route table and ensures the default route to the IGW exists. Idempotent — safe to re-run.',
                ],
                [
                    'step' => 7,
                    'label' => 'Associate public route table with public subnet',
                    'command' => "vpc_id=\$({$vpcLookup}) && pub_subnet=\$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-public-subnet' --query 'Subnets[0].SubnetId' --output text {$profileFlag}) && rt_id=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-public-rt' --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && current_rt=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=association.subnet-id,Values=\$pub_subnet\" --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && if [ \"\$current_rt\" = \"\$rt_id\" ]; then echo 'Already associated'; else aws ec2 associate-route-table {$regionFlag} --subnet-id \"\$pub_subnet\" --route-table-id \"\$rt_id\" {$profileFlag} >/dev/null && echo 'Associated'; fi",
                    'description' => 'Makes the public subnet route through the Internet Gateway.',
                ],
                [
                    'step' => 8,
                    'label' => 'Create private workload route table',
                    'command' => "vpc_id=\$({$vpcLookup}) && rt_id=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-private-rt' --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && if [ \"\$rt_id\" = \"None\" ] || [ -z \"\$rt_id\" ]; then rt_id=\$(aws ec2 create-route-table {$regionFlag} --vpc-id \"\$vpc_id\" --tag-specifications 'ResourceType=route-table,Tags=[{Key=Name,Value=intelliconops-private-rt},{Key=ManagedBy,Value=IntelliconOps}]' --query 'RouteTable.RouteTableId' --output text {$profileFlag}); fi && echo \"Private RT: \$rt_id\"",
                    'description' => 'Creates or reuses the private route table. It intentionally has no paid NAT Gateway route.',
                ],
                [
                    'step' => 9,
                    'label' => 'Associate private route table with workload subnet',
                    'command' => "vpc_id=\$({$vpcLookup}) && priv_subnet=\$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-workload-subnet' --query 'Subnets[0].SubnetId' --output text {$profileFlag}) && rt_id=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-private-rt' --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && current_rt=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=association.subnet-id,Values=\$priv_subnet\" --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && if [ \"\$current_rt\" = \"\$rt_id\" ]; then echo 'Already associated'; else aws ec2 associate-route-table {$regionFlag} --subnet-id \"\$priv_subnet\" --route-table-id \"\$rt_id\" {$profileFlag} >/dev/null && echo 'Associated'; fi",
                    'description' => 'Associates the workload subnet with the private route table. The router route is added only after its ENI exists.',
                ],
                [
                    'step' => 10,
                    'label' => 'Create router and workload security groups',
                    'command' => "vpc_id=\$({$vpcLookup}) && sg_id=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=group-name,Values={$sgName}' --query 'SecurityGroups[0].GroupId' --output text {$profileFlag}) && if [ \"\$sg_id\" = \"None\" ] || [ -z \"\$sg_id\" ]; then sg_id=\$(aws ec2 create-security-group {$regionFlag} --group-name {$sgName} --description 'IntelliconOps WireGuard router' --vpc-id \"\$vpc_id\" --tag-specifications 'ResourceType=security-group,Tags=[{Key=Name,Value={$sgName}},{Key=ManagedBy,Value=IntelliconOps}]' --query 'GroupId' --output text {$profileFlag}) || exit 1; fi && echo \"SG: \$sg_id\" && {$ensureWorkloadGroup}",
                    'description' => 'Creates or reuses both the WireGuard router and intelliconops-workload-sg groups in the demo VPC.',
                ],
                [
                    'step' => 11,
                    'label' => 'Add router and private workload ingress rules',
                    'command' => "vpc_id=\$({$vpcLookup}) && sg_id=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=group-name,Values={$sgName}' --query 'SecurityGroups[0].GroupId' --output text {$profileFlag}) && for rule in \"udp {$wgPort} ".($hostIp ? "{$hostIp}/32" : '0.0.0.0/0').'" "tcp 22 '.($hostIp ? "{$hostIp}/32" : '0.0.0.0/0')."\" \"tcp 22 {$wgSubnet}\"; do set -- \$rule; aws ec2 authorize-security-group-ingress {$regionFlag} --group-id \"\$sg_id\" --protocol \"\$1\" --port \"\$2\" --cidr \"\$3\" {$profileFlag} 2> /tmp/intelliconops-sg-error || grep -q InvalidPermission.Duplicate /tmp/intelliconops-sg-error || { cat /tmp/intelliconops-sg-error >&2; exit 1; }; done && rm -f /tmp/intelliconops-sg-error && echo 'Rules ready' && {$workloadIngress}",
                    'description' => 'Allows all workload traffic only from the VPC and WireGuard CIDRs; no public workload ingress is added. Router rules allow WireGuard UDP and SSH TCP. Duplicate rules are treated as already configured. '.($hostIp ? 'Router public access is locked to your configured host IP.' : 'Router public ingress is open for a demo; set your host IP before a longer-lived deployment.'),
                ],
                [
                    'step' => 12,
                    'label' => 'Launch or start WireGuard EC2 router',
                    'command' => "{$ensureKeyPair} && vpc_id=\$({$vpcLookup}) && existing=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" \"Name=tag:Name,Values={$routerName}\" \"Name=instance-state-name,Values=pending,running,stopping,stopped\" --query 'Reservations[0].Instances[0].InstanceId' --output text {$profileFlag}) && if [ \"\$existing\" != \"None\" ] && [ -n \"\$existing\" ]; then state=\$(aws ec2 describe-instances {$regionFlag} --instance-ids \"\$existing\" --query 'Reservations[0].Instances[0].State.Name' --output text {$profileFlag}); if [ \"\$state\" = stopped ]; then aws ec2 start-instances {$regionFlag} --instance-ids \"\$existing\" {$profileFlag} >/dev/null; fi; instance_id=\$existing; else pub_subnet=\$(aws ec2 describe-subnets {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-public-subnet' --query 'Subnets[0].SubnetId' --output text {$profileFlag}) && sg_id=\$(aws ec2 describe-security-groups {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=group-name,Values={$sgName}' --query 'SecurityGroups[0].GroupId' --output text {$profileFlag}) && ami_id=\$(aws ec2 describe-images {$regionFlag} --owners 099720109477 --filters \"Name=name,Values=ubuntu/images/hvm-ssd-gp3/ubuntu-noble-24.04-{$amiArch}-server-*\" \"Name=state,Values=available\" --query \"Images | sort_by(@, &CreationDate) | [-1].ImageId\" --output text {$profileFlag}) && instance_id=\$(aws ec2 run-instances {$regionFlag} --image-id \"\$ami_id\" --instance-type {$instanceType} --key-name {$keyName} --subnet-id \"\$pub_subnet\" --private-ip-address {$routerIp} --associate-public-ip-address --security-group-ids \"\$sg_id\" --tag-specifications 'ResourceType=instance,Tags=[{Key=Name,Value={$routerName}},{Key=ManagedBy,Value=IntelliconOps}]' --query 'Instances[0].InstanceId' --output text {$profileFlag}); fi && aws ec2 wait instance-running {$regionFlag} --instance-ids \"\$instance_id\" {$profileFlag} && echo \"Router: \$instance_id\"",
                    'description' => "Reimports the existing public key if necessary, then launches an Ubuntu 24.04 {$amiArch} router or starts the stopped router.",
                ],
                [
                    'step' => 13,
                    'label' => 'Assign stable Elastic IP to router',
                    'command' => "vpc_id=\$({$vpcLookup}) && instance_id=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" \"Name=tag:Name,Values={$routerName}\" \"Name=instance-state-name,Values=running\" --query 'Reservations[0].Instances[0].InstanceId' --output text {$profileFlag}) && allocation_id=\$(aws ec2 describe-addresses {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-wg-router-eip' --query 'Addresses[0].AllocationId' --output text {$profileFlag}) && if [ \"\$allocation_id\" = \"None\" ] || [ -z \"\$allocation_id\" ]; then allocation_id=\$(aws ec2 allocate-address {$regionFlag} --domain vpc --tag-specifications 'ResourceType=elastic-ip,Tags=[{Key=Name,Value=intelliconops-wg-router-eip},{Key=ManagedBy,Value=IntelliconOps}]' --query 'AllocationId' --output text {$profileFlag}); fi && aws ec2 associate-address {$regionFlag} --instance-id \"\$instance_id\" --allocation-id \"\$allocation_id\" --allow-reassociation {$profileFlag} >/dev/null && aws ec2 describe-addresses {$regionFlag} --allocation-ids \"\$allocation_id\" --query 'Addresses[0].PublicIp' --output text {$profileFlag}",
                    'description' => 'Assigns one stable public IPv4 address to the router so stopping and starting it does not break the WireGuard endpoint.',
                ],
                [
                    'step' => 14,
                    'label' => 'Install WireGuard on router',
                    'command' => "vpc_id=\$({$vpcLookup}) && router_ip=\$(aws ec2 describe-addresses {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-wg-router-eip' --query 'Addresses[0].PublicIp' --output text {$profileFlag}) && for attempt in \$(seq 1 30); do if ssh -i /workspace/aws/intelliconops-key.pem -o StrictHostKeyChecking=accept-new -o ConnectTimeout=10 ubuntu@\$router_ip 'sudo apt-get update -qq && sudo apt-get install -y -qq wireguard iptables && echo OK'; then exit 0; fi; echo \"Waiting for router SSH (\$attempt/30)...\"; sleep 5; done; exit 1",
                    'description' => 'Waits for SSH and installs WireGuard and iptables using the mounted EC2 private key.',
                ],
                [
                    'step' => 15,
                    'label' => 'Enable persistent IP forwarding on router',
                    'command' => "router_ip=\$(aws ec2 describe-addresses {$regionFlag} --filters 'Name=tag:Name,Values=intelliconops-wg-router-eip' --query 'Addresses[0].PublicIp' --output text {$profileFlag}) && ssh -i /workspace/aws/intelliconops-key.pem -o StrictHostKeyChecking=accept-new ubuntu@\$router_ip \"echo 'net.ipv4.ip_forward=1' | sudo tee /etc/sysctl.d/99-intelliconops-wireguard.conf >/dev/null && sudo sysctl --system >/dev/null && echo 'IP forwarding enabled'\"",
                    'description' => 'Enables and persists kernel forwarding so the instance can route tunnel and workload traffic.',
                ],
                [
                    'step' => 16,
                    'label' => 'Disable source/destination check on router ENI',
                    'command' => "vpc_id=\$({$vpcLookup}) && eni_id=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" \"Name=tag:Name,Values={$routerName}\" \"Name=instance-state-name,Values=running\" --query \"Reservations[0].Instances[0].NetworkInterfaces[0].NetworkInterfaceId\" --output text {$profileFlag}) && aws ec2 modify-network-interface-attribute {$regionFlag} --network-interface-id \"\$eni_id\" --no-source-dest-check {$profileFlag} && echo \"Source/dest check disabled on ENI: \$eni_id\"",
                    'description' => 'Allows the EC2 instance to forward packets for the workload subnet.',
                ],
                [
                    'step' => 17,
                    'label' => 'Route workload internet traffic through router',
                    'command' => "vpc_id=\$({$vpcLookup}) && rt_id=\$(aws ec2 describe-route-tables {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values=intelliconops-private-rt' --query 'RouteTables[0].RouteTableId' --output text {$profileFlag}) && eni_id=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" \"Name=tag:Name,Values={$routerName}\" \"Name=instance-state-name,Values=running\" --query \"Reservations[0].Instances[0].NetworkInterfaces[0].NetworkInterfaceId\" --output text {$profileFlag}) && if aws ec2 create-route {$regionFlag} --route-table-id \"\$rt_id\" --destination-cidr-block 0.0.0.0/0 --network-interface-id \"\$eni_id\" {$profileFlag} >/dev/null 2>&1; then echo 'Router route created'; else aws ec2 replace-route {$regionFlag} --route-table-id \"\$rt_id\" --destination-cidr-block 0.0.0.0/0 --network-interface-id \"\$eni_id\" {$profileFlag} >/dev/null && echo 'Router route updated'; fi",
                    'description' => 'Uses the existing EC2 router for private-subnet egress. This replaces the managed NAT Gateway and its hourly charge.',
                ],
                [
                    'step' => 18,
                    'label' => 'Generate WireGuard keys and configure router',
                    'command' => $awsRouterSetupCommand,
                    'description' => 'Generates a stage-specific host key, preserves the other release-stage peers, reloads the router, and outputs the host configuration.',
                ],
            ],
            'verify_commands' => [
                [
                    'step' => 19,
                    'label' => 'Verify WireGuard tunnel — router reachable',
                    'command' => $tcpCheck($routerTunnelIp, 'WireGuard router reachable via tunnel'),
                    'description' => 'Checks that TCP port 22 on the router tunnel IP is reachable from inside the Python worker container.',
                ],
                [
                    'step' => 20,
                    'label' => 'Verify WireGuard tunnel — workload route',
                    'command' => $tcpCheck($routerIp, 'Workload subnet reachable via WireGuard'),
                    'description' => "Confirms the worker can reach the router's VPC private IP ({$routerIp}) over the WireGuard tunnel. Verifies MASQUERADE forwarding is working.",
                ],
                [
                    'step' => 21,
                    'label' => 'Verify WireGuard handshake',
                    'command' => "vpc_id=\$({$vpcLookup}) && router_ip=\$(aws ec2 describe-instances {$regionFlag} --filters \"Name=vpc-id,Values=\$vpc_id\" 'Name=tag:Name,Values={$routerName}' 'Name=instance-state-name,Values=running' --query 'Reservations[0].Instances[0].PublicIpAddress' --output text {$profileFlag}) && ssh -i /workspace/aws/intelliconops-key.pem -o StrictHostKeyChecking=accept-new ubuntu@\$router_ip 'if sudo wg show wg0 latest-handshakes | awk \"\\\$2 > systime() - 180 { found=1 } END { exit !found }\"; then echo WIREGUARD_HANDSHAKE_OK; else echo WIREGUARD_HANDSHAKE_STALE; exit 1; fi'",
                    'description' => 'SSHs into the router and checks that WireGuard has recorded a handshake in the last 3 minutes.',
                ],
            ],
            'warnings' => [
                'The EC2 router, its root volume, and one public IPv4 address have ongoing AWS charges. No managed NAT Gateway is created.',
                'Stop the router between demonstrations to reduce compute cost; keep the Elastic IP associated, or destroy the demo to stop all related charges.',
                'WireGuard is open-source — no account or subscription needed. Install with: apt install wireguard.',
                $hostIp
                    ? 'Router ingress is restricted to the configured host public IP, plus SSH over the WireGuard subnet.'
                    : 'For a short demo, public WireGuard and SSH ingress are open. Configure the host public IP before leaving this environment running.',
                'The private workload subnet routes outbound traffic through the EC2 router, avoiding the managed NAT Gateway hourly charge.',
            ],
        ];
    }

    private function gcpVpcPlan(CloudAccount $account): array
    {
        $config = $account->connectivity_config ?? [];
        $region = $config['gcp_region'] ?? 'europe-west2';
        $zone = "{$region}-a";
        $subnetCidr = $config['gcp_subnet_cidr'] ?? '10.154.0.0/20';
        $wgSubnet = $config['wg_tunnel_subnet'] ?? '10.99.2.0/24';
        $wgPort = $config['wg_listen_port'] ?? '51820';
        $routerName = $config['router_vm_name'] ?? 'intelliconops-wg-router';
        $routerSize = $config['gcp_router_machine_type'] ?? 'e2-micro';
        $routerIp = $config['router_private_ip'] ?? '10.154.0.10';
        $networkName = $config['gcp_network_name'] ?? 'intelliconops-vpc';
        $subnetName = $config['gcp_subnet_name'] ?? 'intelliconops-subnet';
        $fwRuleName = $config['fw_rule_name'] ?? 'intelliconops-wg-fw';
        $staticIpName = 'intelliconops-wg-router-ip';

        // The release-stage host address is environment-specific; the router is .2.
        $wgPrefix = rtrim(implode('.', array_slice(explode('.', explode('/', $wgSubnet)[0]), 0, 3)), '.');
        $hostTunnelIp = $this->hostTunnelIp($wgPrefix);
        $routerTunnelIp = "{$wgPrefix}.2";

        $tcpCheck = static function (string $host, string $message): string {
            $python = sprintf(
                'import socket; s=socket.create_connection((%s, 22), 5); print(%s); s.close()',
                json_encode($host, JSON_THROW_ON_ERROR),
                json_encode($message, JSON_THROW_ON_ERROR),
            );

            return 'python3 -c '.escapeshellarg($python);
        };

        // WireGuard setup script that runs on the router via gcloud ssh
        $wgSetupScript = <<<'SHELL'
set -e
sudo apt-get update -qq && sudo apt-get install -y -qq wireguard

# Router keys (persisted)
if ! sudo test -f /etc/wireguard/privatekey; then
    sudo mkdir -p /etc/wireguard
    wg genkey | sudo tee /etc/wireguard/privatekey > /dev/null
    sudo chmod 600 /etc/wireguard/privatekey
fi
ROUTER_PRIV=$(sudo cat /etc/wireguard/privatekey)
ROUTER_PUB=$(echo "$ROUTER_PRIV" | wg pubkey)

# Generate host keys
HOST_PRIV=$(wg genkey)
HOST_PUB=$(echo "$HOST_PRIV" | wg pubkey)

# Auto-detect primary network interface
IFACE=$(ip -o -4 route show default | awk '{print $5}')
if [ -z "$IFACE" ]; then IFACE=ens4; fi
echo "Using interface: $IFACE"

# Enable IP forwarding BEFORE starting WireGuard
sudo sysctl -w net.ipv4.ip_forward=1
echo 'net.ipv4.ip_forward=1' | sudo tee /etc/sysctl.d/99-wireguard.conf > /dev/null

# Determine iptables variant (Ubuntu 24.04 uses nftables by default)
if command -v iptables-legacy &>/dev/null && sudo iptables-legacy -L -n &>/dev/null; then
    IPT=iptables-legacy
else
    IPT=iptables
fi
echo "Using iptables: $IPT"

# Create the router interface once, then replace only this environment's peer.
if ! sudo test -f /etc/wireguard/wg0.conf; then
sudo tee /etc/wireguard/wg0.conf > /dev/null <<EOF
[Interface]
Address = __ROUTER_TUNNEL_IP__/32
ListenPort = __WG_PORT__
PrivateKey = $ROUTER_PRIV
PostUp = $IPT -A FORWARD -i wg0 -j ACCEPT
PostUp = $IPT -t nat -A POSTROUTING -o $IFACE -j MASQUERADE
PostDown = $IPT -D FORWARD -i wg0 -j ACCEPT
PostDown = $IPT -t nat -D POSTROUTING -o $IFACE -j MASQUERADE
EOF
fi

__UPSERT_WG_PEER__
upsert_wg_peer __HOST_TUNNEL_IP__/32 "$HOST_PUB"

# Reload the complete persisted peer set.
sudo systemctl restart wg-quick@wg0 2>/dev/null || {
    sudo wg-quick down wg0 2>/dev/null || true
    sudo wg-quick up wg0
}

# Also enable the systemd service for persistence (non-fatal if it fails)
sudo systemctl enable wg-quick@wg0 2>/dev/null || true

# Enable IP forwarding
sudo sysctl -w net.ipv4.ip_forward=1
echo 'net.ipv4.ip_forward=1' | sudo tee /etc/sysctl.d/99-wireguard.conf > /dev/null

# Output host config and keys (captured by controller)
echo "ROUTER_PUBLIC_KEY=$ROUTER_PUB"
echo "HOST_PRIVATE_KEY=$HOST_PRIV"
SHELL;

        // Escape the script for passing via SSH, replacing placeholders
        $wgSetupScript = str_replace(
            ['__UPSERT_WG_PEER__', '__WG_PORT__', '__ROUTER_TUNNEL_IP__', '__HOST_TUNNEL_IP__'],
            [$this->wireguardPeerUpsertScript(), $wgPort, $routerTunnelIp, $hostTunnelIp],
            $wgSetupScript
        );
        $escapedScript = escapeshellarg($wgSetupScript);

        // Get router external IP and run setup via raw SSH
        $setupCommand = "ROUTER_IP=\$(gcloud compute instances describe {$routerName} --zone={$zone} --format='value(networkInterfaces[0].accessConfigs[0].natIP)' 2>&1); if [ -z \"\$ROUTER_IP\" ]; then echo 'ERROR: Could not resolve router external IP. Re-run Steps 4 and 5.'; exit 1; fi; ssh -i /workspace/ssh/automation_ed25519 -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 -o BatchMode=yes intelliconops@\$ROUTER_IP {$escapedScript} 2>&1";

        // Build the host wg config from captured keys (use cut -d= -f2- to preserve = in base64 keys)
        // NOTE: printf arguments must NOT be shell-escaped — the values are plain IPs/CIDRs.
        $hostConfigScript = sprintf(
            'ROUTER_PUB=$(echo "$OUTPUT" | grep "ROUTER_PUBLIC_KEY=" | cut -d= -f2-) && HOST_PRIV=$(echo "$OUTPUT" | grep "HOST_PRIVATE_KEY=" | cut -d= -f2-) && ROUTER_PUBIP=$(gcloud compute addresses describe %s --region=%s --format="value(address)") && printf "[Interface]\nAddress = %s/32\nPrivateKey = $HOST_PRIV\n\n[Peer]\nPublicKey = $ROUTER_PUB\nEndpoint = $ROUTER_PUBIP:%s\nAllowedIPs = %s,%s/32\nPersistentKeepalive = 25\n"',
            escapeshellarg($staticIpName),
            escapeshellarg($region),
            $hostTunnelIp,
            $wgPort,
            $subnetCidr,
            $routerTunnelIp,
        );

        return [
            'commands' => [
                [
                    'step' => 1,
                    'label' => 'Create VPC network',
                    'command' => "gcloud compute networks create {$networkName} --subnet-mode=custom --description='IntelliconOps managed VPC' 2>/dev/null && echo 'VPC created' || echo 'VPC may already exist'",
                    'description' => 'Creates a custom-mode VPC network for IntelliconOps resources.',
                ],
                [
                    'step' => 2,
                    'label' => 'Create workload subnet',
                    'command' => "gcloud compute networks subnets create {$subnetName} --network={$networkName} --region={$region} --range={$subnetCidr} --enable-private-ip-google-access 2>/dev/null && echo 'Subnet created' || echo 'Subnet may already exist'",
                    'description' => 'Creates the workload subnet where the router and workload VMs will be placed. Private Google Access is enabled for package updates without public IPs.',
                ],
                [
                    'step' => 3,
                    'label' => 'Create firewall rule for WireGuard and SSH',
                    'command' => "gcloud compute firewall-rules create {$fwRuleName} --network={$networkName} --allow udp:{$wgPort},tcp:22 --source-ranges=0.0.0.0/0 --description='WireGuard and SSH from IntelliconOps worker' 2>/dev/null && echo 'Firewall rule created' || echo 'Firewall rule may already exist'",
                    'description' => 'Allows WireGuard UDP and SSH TCP from any source. WireGuard silently drops unauthenticated packets — this is safe.',
                ],
                [
                    'step' => 4,
                    'label' => 'Reserve static external IP',
                    'command' => "gcloud compute addresses create {$staticIpName} --region={$region} 2>/dev/null && echo 'Static IP reserved' || echo 'Static IP may already exist'",
                    'description' => 'Reserves a regional static external IP address for the WireGuard router.',
                ],
                [
                    'step' => 5,
                    'label' => 'Create WireGuard router VM',
                    'command' => "gcloud compute instances describe {$routerName} --zone={$zone} --format='value(name)' 2>/dev/null | grep -q . && echo 'Router VM already exists, updating SSH key...' && gcloud compute instances add-metadata {$routerName} --zone={$zone} --metadata=ssh-keys=\"intelliconops:\$(cat /workspace/ssh/automation_ed25519.pub)\" 2>/dev/null && gcloud compute instances describe {$routerName} --zone={$zone} --format='value(networkInterfaces[0].accessConfigs[0].natIP)' 2>/dev/null | grep -q . && echo 'VM has external IP' || echo 'VM missing external IP - check Step 4' || gcloud compute instances create {$routerName} --zone={$zone} --machine-type={$routerSize} --subnet={$subnetName} --private-network-ip={$routerIp} --address={$staticIpName} --image-family=ubuntu-2404-lts-amd64 --image-project=ubuntu-os-cloud --boot-disk-size=10GB --boot-disk-type=pd-balanced --metadata=managed-by=intelliconops --metadata=ssh-keys=\"intelliconops:\$(cat /workspace/ssh/automation_ed25519.pub)\" --tags=wg-router 2>/dev/null && echo 'Router VM created' || echo 'Router VM creation failed'",
                    'description' => 'Creates the router VM with a static private IP, the reserved external IP, and the automation SSH key. Uses Ubuntu 24.04 LTS.',
                ],
                [
                    'step' => 6,
                    'label' => 'Install WireGuard on router',
                    'command' => "ROUTER_IP=\$(gcloud compute instances describe {$routerName} --zone={$zone} --format='value(networkInterfaces[0].accessConfigs[0].natIP)' 2>/dev/null) && [ -n \"\$ROUTER_IP\" ] && ssh -i /workspace/ssh/automation_ed25519 -o StrictHostKeyChecking=accept-new -o ConnectTimeout=15 -o BatchMode=yes intelliconops@\$ROUTER_IP 'sudo apt-get update -qq && sudo apt-get install -y -qq wireguard && echo WIREGUARD_INSTALLED' 2>&1 || echo \"ERROR: Cannot SSH to router at \$ROUTER_IP. VM may still be booting or SSH key not yet applied. Wait 30s and re-run this step.\"",
                    'description' => 'SSHes into the router VM via its external IP using the automation SSH key. Requires the VM to be in RUNNING state from Step 5.',
                ],
                [
                    'step' => 7,
                    'label' => 'Configure WireGuard on router & capture host config',
                    'command' => "OUTPUT=\$({$setupCommand}); RC=\$?; echo \"\$OUTPUT\"; if [ \$RC -ne 0 ]; then echo 'SSH_SETUP_FAILED'; exit 1; fi; echo __WGHOST_BEGIN__; {$hostConfigScript}; echo __WGHOST_END__",
                    'description' => 'Generates keys, creates wg0.conf on the router with IP forwarding, starts the service. The host-side WireGuard config is captured automatically and used by Step 8 — no copy/paste needed.',
                ],
                [
                    'step' => 8,
                    'label' => 'Connect worker to the tunnel (automatic)',
                    'command' => 'AUTOMATIC: applies the WireGuard config captured in Step 7 inside the worker container and brings up the tunnel. No host commands required.',
                    'description' => 'One click: pushes the host config captured in Step 7 into the Python worker, writes /etc/wireguard/wgN.conf, and runs wg-quick up wgN inside the container.',
                ],
            ],
            'manual_steps' => [],
            'verify_commands' => [
                [
                    'step' => 9,
                    'label' => 'Verify WireGuard tunnel — router reachable',
                    'command' => $tcpCheck($routerTunnelIp, 'Router reachable via WireGuard'),
                    'description' => 'Checks that TCP port 22 on the router tunnel IP is reachable from inside the Python worker container.',
                ],
                [
                    'step' => 10,
                    'label' => 'Verify WireGuard tunnel — workload route',
                    'command' => $tcpCheck($routerIp, 'GCP VPC reachable via WireGuard'),
                    'description' => 'Confirms that the worker can reach the router private IP in the GCP workload subnet over TCP port 22.',
                ],
                [
                    'step' => 11,
                    'label' => 'Verify WireGuard handshake',
                    'command' => "gcloud compute ssh {$routerName} --zone={$zone} --command='if sudo wg show wg0 latest-handshakes | awk \"\\\$2 > systime() - 180 { found=1 } END { exit !found }\"; then echo WIREGUARD_HANDSHAKE_OK; else echo WIREGUARD_HANDSHAKE_STALE; exit 1; fi' -- -o StrictHostKeyChecking=accept-new 2>/dev/null",
                    'description' => 'SSHes into the router and checks that WireGuard has recorded a handshake in the last 3 minutes.',
                ],
            ],
            'warnings' => [
                'The router VM (~$7/mo for e2-micro) has ongoing GCP charges and must remain running.',
                'WireGuard is open-source — no account or subscription needed.',
                'The router has a public IP. The firewall rule allows WireGuard UDP from any source — WireGuard silently drops unauthenticated packets, so this is safe.',
                'Both peer keys are auto-generated. The host config output is ready to use.',
                'The tunnel subnet (10.99.2.0/24) must not overlap with Azure (10.99.0.0/24) or AWS (10.99.1.0/24) tunnels.',
            ],
        ];
    }

    private function hostTunnelIp(string $wgPrefix): string
    {
        $configured = config('connectivity.wireguard_peer_octet');
        $octet = $configured !== null && $configured !== ''
            ? filter_var($configured, FILTER_VALIDATE_INT)
            : match (config('app.env')) {
                'staging' => 3,
                'production' => 4,
                default => 1,
            };

        if ($octet === false || $octet < 1 || $octet > 254 || $octet === 2) {
            throw new \LogicException('WIREGUARD_PEER_OCTET must be between 1 and 254 and cannot use the router address 2.');
        }

        return "{$wgPrefix}.{$octet}";
    }

    /**
     * Shell helper that atomically replaces the peer owning one AllowedIPs
     * address while preserving peers belonging to the other release stages.
     */
    private function wireguardPeerUpsertScript(): string
    {
        return <<<'SHELL'
upsert_wg_peer() {
    target="$1"
    public_key="$2"
    config=/etc/wireguard/wg0.conf
    tmp=$(mktemp)

    sudo awk -v target="$target" '
        BEGIN { RS=""; ORS="\n\n" }
        function trim(value) {
            gsub(/^[[:space:]]+|[[:space:]]+$/, "", value)
            return value
        }
        {
            drop = 0
            if ($0 ~ /^\[Peer\]/) {
                count = split($0, lines, "\n")
                for (i = 1; i <= count; i++) {
                    if (lines[i] ~ /^[[:space:]]*AllowedIPs[[:space:]]*=/) {
                        value = lines[i]
                        sub(/^[^=]*=/, "", value)
                        ip_count = split(value, ips, ",")
                        for (j = 1; j <= ip_count; j++) {
                            if (trim(ips[j]) == target) drop = 1
                        }
                    }
                }
            }
            if (! drop) print $0
        }
    ' "$config" > "$tmp"
    printf '[Peer]\nPublicKey = %s\nAllowedIPs = %s\n' "$public_key" "$target" >> "$tmp"
    sudo install -m 600 "$tmp" "$config"
    rm -f "$tmp"
}
SHELL;
    }

    private function cidrsOverlap(string $cidr1, string $cidr2): bool
    {
        if (empty($cidr1) || empty($cidr2)) {
            return false;
        }

        $net1 = $this->cidrToRange($cidr1);
        $net2 = $this->cidrToRange($cidr2);

        if ($net1 === null || $net2 === null) {
            return false;
        }

        return ($net1['start'] <= $net2['end'] && $net2['start'] <= $net1['start'])
            || ($net2['start'] <= $net1['end'] && $net1['start'] <= $net2['start']);
    }

    private function cidrContainsCidr(string $parent, string $child): bool
    {
        $parentRange = $this->cidrToRange($parent);
        $childRange = $this->cidrToRange($child);

        return $parentRange !== null
            && $childRange !== null
            && $parentRange['start'] <= $childRange['start']
            && $parentRange['end'] >= $childRange['end'];
    }

    private function cidrContainsIp(string $cidr, string $ip): bool
    {
        $range = $this->cidrToRange($cidr);
        $address = ip2long($ip);

        return $range !== null
            && $address !== false
            && $address > $range['start']
            && $address < $range['end'];
    }

    /** @return array{start: int, end: int}|null */
    private function cidrToRange(string $cidr): ?array
    {
        $parts = explode('/', $cidr);
        if (count($parts) !== 2) {
            return null;
        }

        $ip = ip2long($parts[0]);
        $prefix = (int) $parts[1];

        if ($ip === false || $prefix < 0 || $prefix > 32) {
            return null;
        }

        $mask = -1 << (32 - $prefix);
        $start = $ip & $mask;
        $end = $start | (~$mask & 0xFFFFFFFF);

        return ['start' => $start, 'end' => $end];
    }
}
