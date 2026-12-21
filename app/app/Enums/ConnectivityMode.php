<?php

namespace App\Enums;

enum ConnectivityMode: string
{
    case None = 'none';
    case WslP2s = 'wsl-p2s';
    case DigitalOcean = 'digital-ocean';
    case AwsVpc = 'aws-vpc';
    case GcpVpc = 'gcp-vpc';

    public function label(): string
    {
        return match ($this) {
            self::None => 'None — no private connectivity',
            self::WslP2s => 'Azure VPN Gateway (P2S)',
            self::DigitalOcean => 'WireGuard tunnel (Azure)',
            self::AwsVpc => 'WireGuard tunnel (AWS VPC)',
            self::GcpVpc => 'WireGuard tunnel (GCP VPC)',
        };
    }

    public function description(): string
    {
        return match ($this) {
            self::None => 'Workload VMs are unreachable on their private IPs. Only public management APIs work.',
            self::WslP2s => 'Uses an Azure VPN Gateway with OpenVPN. Works from Windows, Mac, or Linux. Provisioning takes 30–45 minutes. Costs ~$140/mo. For WSL, route inheritance requires mirrored networking mode.',
            self::DigitalOcean => 'Open-source WireGuard — no account or subscription needed. An Azure B1s VM (~$5/mo) acts as the VNet router. Provisions in ~2 minutes, works from any host, and the same config works in both dev and production.',
            self::AwsVpc => 'Open-source WireGuard router inside your AWS VPC. An EC2 t4g.nano instance (~$3/mo) bridges your host to private workload subnets via an encrypted tunnel. Provisions in ~2 minutes using AWS CLI.',
            self::GcpVpc => 'Open-source WireGuard router inside your GCP VPC. An e2-micro Compute Engine VM (~$7/mo) bridges the worker to workload VMs via an encrypted tunnel. Provisions in ~2 minutes using gcloud CLI.',
        };
    }

    public function requiresAzureGateway(): bool
    {
        return $this === self::WslP2s;
    }

    public function requiresAzureRouterVm(): bool
    {
        return $this === self::DigitalOcean;
    }

    public function requiresAwsVpc(): bool
    {
        return $this === self::AwsVpc;
    }

    /** @return array<string, array{name: string, required: bool, description: string}> */
    public function configFields(): array
    {
        return match ($this) {
            self::None => [],

            self::WslP2s => [
                'vpn_gateway_sku' => ['name' => 'VPN Gateway SKU', 'required' => false, 'description' => 'Azure VPN Gateway SKU (default: VpnGw1)'],
                'p2s_client_pool' => ['name' => 'P2S client address pool', 'required' => true, 'description' => 'CIDR for VPN clients, e.g. 10.250.0.0/24'],
                'gateway_subnet_prefix' => ['name' => 'GatewaySubnet prefix', 'required' => false, 'description' => 'CIDR for GatewaySubnet, e.g. 10.0.1.0/27'],
                'entra_audience' => ['name' => 'Entra audience', 'required' => false, 'description' => 'Azure VPN Client audience URI'],
                'entra_tenant' => ['name' => 'Entra tenant ID', 'required' => false, 'description' => 'Tenant ID for P2S authentication (defaults to account tenant)'],
            ],

            self::DigitalOcean => [
                'do_public_ip' => ['name' => 'DO droplet public IP', 'required' => true, 'description' => 'Public IPv4 address of the Digital Ocean droplet'],
                'wg_tunnel_subnet' => ['name' => 'WireGuard tunnel subnet', 'required' => false, 'description' => 'CIDR for the tunnel, e.g. 10.99.0.0/24'],
                'wg_listen_port' => ['name' => 'WireGuard listen port', 'required' => false, 'description' => 'UDP port for WireGuard (default: 51820)'],
                'azure_router_vm_size' => ['name' => 'Azure router VM size', 'required' => false, 'description' => 'Azure VM size for the WireGuard router. Step 9 auto-selects a quota-safe size; this is only a fallback (default: Standard_D2s_v5)'],
                'azure_router_private_ip' => ['name' => 'Azure router private IP', 'required' => false, 'description' => 'Static private IP for the router VM, e.g. 10.0.0.100'],
            ],

            self::AwsVpc => [
                'aws_region' => ['name' => 'AWS region', 'required' => true, 'description' => 'AWS region for the VPC, e.g. eu-west-2'],
                'vpc_cidr' => ['name' => 'VPC CIDR', 'required' => false, 'description' => 'CIDR for the VPC, e.g. 10.0.0.0/16'],
                'public_subnet_cidr' => ['name' => 'Public subnet CIDR', 'required' => false, 'description' => 'CIDR for the public (router) subnet, e.g. 10.0.0.0/24'],
                'private_subnet_cidr' => ['name' => 'Workload subnet CIDR', 'required' => true, 'description' => 'CIDR for the private workload subnet, e.g. 10.0.1.0/24'],
                'wg_tunnel_subnet' => ['name' => 'WireGuard tunnel subnet', 'required' => false, 'description' => 'CIDR for the tunnel, e.g. 10.99.0.0/24'],
                'wg_listen_port' => ['name' => 'WireGuard listen port', 'required' => false, 'description' => 'UDP port for WireGuard (default: 51820)'],
                'router_instance_type' => ['name' => 'Router EC2 instance type', 'required' => false, 'description' => 'EC2 instance type for the WireGuard router (default: t4g.nano)'],
                'router_private_ip' => ['name' => 'Router private IP', 'required' => false, 'description' => 'Static private IP for the router in the public subnet, e.g. 10.0.0.10'],
                'host_public_ip' => ['name' => 'Your host public IP', 'required' => false, 'description' => 'Lock WireGuard inbound to your IP. Leave empty for any IP.'],
                'key_name' => ['name' => 'EC2 key pair name', 'required' => true, 'description' => 'Existing EC2 key pair for initial router SSH access. Create in EC2 → Key Pairs first.'],
            ],

            self::GcpVpc => [
                'gcp_region' => ['name' => 'GCP region', 'required' => true, 'description' => 'GCP region for the VPC, e.g. europe-west2'],
                'gcp_subnet_cidr' => ['name' => 'Subnet CIDR', 'required' => true, 'description' => 'CIDR for the workload subnet, e.g. 10.154.0.0/20'],
                'gcp_network_name' => ['name' => 'VPC network name', 'required' => false, 'description' => 'GCP VPC network name (default: intelliconops-vpc)'],
                'gcp_subnet_name' => ['name' => 'Subnet name', 'required' => false, 'description' => 'GCP subnet name (default: intelliconops-subnet)'],
                'wg_tunnel_subnet' => ['name' => 'WireGuard tunnel subnet', 'required' => false, 'description' => 'CIDR for the tunnel, e.g. 10.99.2.0/24. Must not overlap with Azure (10.99.0.0/24) or AWS (10.99.1.0/24) tunnels.'],
                'wg_listen_port' => ['name' => 'WireGuard listen port', 'required' => false, 'description' => 'UDP port for WireGuard (default: 51820)'],
                'gcp_router_machine_type' => ['name' => 'Router machine type', 'required' => false, 'description' => 'GCP machine type for the WireGuard router (default: e2-micro)'],
                'router_private_ip' => ['name' => 'Router private IP', 'required' => false, 'description' => 'Static private IP for the router, e.g. 10.154.0.10'],
                'router_vm_name' => ['name' => 'Router VM name', 'required' => false, 'description' => 'Name for the WireGuard router VM (default: intelliconops-wg-router)'],
                'fw_rule_name' => ['name' => 'Firewall rule name', 'required' => false, 'description' => 'Name for the GCP firewall rule (default: intelliconops-wg-fw)'],
            ],
        };
    }
}
